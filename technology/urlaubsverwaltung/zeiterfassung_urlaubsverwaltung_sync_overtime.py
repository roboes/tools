## Zeiterfassung → Urlaubsverwaltung Sync Overtime
# Last update: 2026-12-31

"""
Reads worked hours per day from Zeiterfassung's Postgres `time_entry` table and upserts them as "external" overtime records into Urlaubsverwaltung's Postgres `overtime` table - the same shape UV's own (SaaS-only) overtime-sync feature would produce, using the idempotency mechanism UV's OSS code already ships for exactly this purpose (OvertimeRepository.findByPersonIdAndStartDateAndEndDateAndExternalIsTrue).

Per day: delta = worked - should, both calculated the way Zeiterfassung does it:
- worked = work entries minus breaks according to Zeiterfassung's "subtract break from time entry" setting (WorkDurationCalculationService)
- should = contracted hours from `working_time`, 0 on public holidays, reduced by absences, company closures and the day's overtime reduction (WorkingTimeCalendar.shouldWorkingHours). Urlaubsverwaltung deducts the reduction itself, so leaving it in `should` would count it twice.
Days with should > 0 and no time entry count as minus hours, starting with the person's first time entry ever.
People are matched by Keycloak subject (Urlaubsverwaltung person.username = Zeiterfassung tenant_user.uuid), falling back to email for people who haven't logged in to Urlaubsverwaltung yet.

Set DRY_RUN=1 to log every value without writing anything.

Set UV_BASE_URL, KEYCLOAK_TOKEN_URL, UV_OIDC_CLIENT_ID, UV_OIDC_CLIENT_SECRET,
SYNC_BOT_USERNAME and SYNC_BOT_PASSWORD to the same values used by the absence sync.
The holiday settings in both applications must match for each employee.
The cleanup can update or delete any external single-day overtime row for matched
employees inside the window, not only rows created by this script.
Exits with 1 if some people were skipped because of an error that needs attention.

Requires: pip install psycopg2-binary
"""

import json
import logging
import os
import re
import sys
from datetime import UTC, date, datetime, timedelta
from urllib.parse import urlencode
from urllib.request import Request, urlopen
from zoneinfo import ZoneInfo

import psycopg2
from psycopg2.extras import execute_values

logging.basicConfig(level=logging.INFO, format='%(asctime)s %(levelname)s %(message)s')
log = logging.getLogger('zf-uv-overtime-sync')

# Settings

# Zeiterfassung database (source)
ZF_DB_HOST = os.environ.get('ZF_DB_HOST', 'localhost')
ZF_DB_PORT = int(os.environ.get('ZF_DB_PORT', '5433'))
ZF_DB_NAME = os.environ['ZF_DB_NAME']
ZF_DB_USER = os.environ['ZF_DB_USER']
ZF_DB_PASSWORD = os.environ['ZF_DB_PASSWORD']
ZF_TENANT_ID = os.environ.get('ZF_TENANT_ID', 'default')
# Fixed to Europe/Berlin, matching UserSettingsProviderImpl.zoneId() in the Java app - not user-configurable there either, see that class's comment for why
ZF_TIMEZONE = ZoneInfo(os.environ.get('ZF_TIMEZONE', 'Europe/Berlin'))

# Urlaubsverwaltung database (destination)
UV_DB_HOST = os.environ.get('UV_DB_HOST', 'localhost')
UV_DB_PORT = int(os.environ.get('UV_DB_PORT', '5434'))
UV_DB_NAME = os.environ['UV_DB_NAME']
UV_DB_USER = os.environ['UV_DB_USER']
UV_DB_PASSWORD = os.environ['UV_DB_PASSWORD']
UV_TENANT_ID = os.environ.get('UV_TENANT_ID', 'default')

# Sync window: never sync "today" or later - only fully-finished past days - and stay clear of Zeiterfassung's own time-entry lock window (default 2 days, configurable in its admin settings) so a day a user might still be actively editing is never read
SYNC_WINDOW_PAST_DAYS = int(os.environ.get('SYNC_WINDOW_PAST_DAYS', '45'))
SYNC_MIN_DAYS_AGO = int(os.environ.get('SYNC_MIN_DAYS_AGO', '2'))
DRY_RUN = os.environ.get('DRY_RUN', '') == '1'

# Urlaubsverwaltung API and sync-bot credentials (same as the absence sync).
UV_BASE_URL = os.environ['UV_BASE_URL'].rstrip('/')
KEYCLOAK_TOKEN_URL = os.environ['KEYCLOAK_TOKEN_URL']
UV_OIDC_CLIENT_ID = os.environ['UV_OIDC_CLIENT_ID']
UV_OIDC_CLIENT_SECRET = os.environ['UV_OIDC_CLIENT_SECRET']
SYNC_BOT_USERNAME = os.environ['SYNC_BOT_USERNAME']
SYNC_BOT_PASSWORD = os.environ['SYNC_BOT_PASSWORD']


_ISO_DURATION_RE = re.compile(r'^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?$')


def parse_iso_duration_seconds(value: str) -> int:
    """Parses java.time.Duration strings as Zeiterfassung stores them (PT7H, PT7H30M, PT0S, PT0.5S)."""
    m = _ISO_DURATION_RE.match(value)
    if not m or value == 'PT':
        raise ValueError(f'Unexpected working_time duration format: {value!r}')
    h, mi, s = m.groups()
    return round(int(h or 0) * 3600 + int(mi or 0) * 60 + float(s or 0))


WEEKDAY_COLUMNS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday']


def build_working_time_schedules(zf_conn) -> dict[int, list[tuple]]:
    """Returns tenant_user.id → list of (valid_from_or_None, [seconds_mon..seconds_sun], federal_state, works_on_public_holiday), sorted with NULL valid_from first (earliest), then ascending by date. GLOBAL / NULL values are resolved from the global setting."""
    with zf_conn.cursor() as cur:
        cur.execute('SELECT federal_state, works_on_public_holiday FROM settings_federal_state WHERE tenant_id = %s', (ZF_TENANT_ID,))
        settings = cur.fetchone()
        global_state, global_works = settings or ('NONE', False)  # FederalStateSettings.DEFAULT
        cur.execute(
            f"""
            SELECT user_id, valid_from, federal_state, works_on_public_holiday, {', '.join(WEEKDAY_COLUMNS)}
            FROM working_time
            WHERE tenant_id = %s
            ORDER BY user_id, valid_from ASC NULLS FIRST
            """,
            (ZF_TENANT_ID,),
        )
        schedules: dict[int, list[tuple]] = {}
        for user_id, valid_from, state, works, *days in cur.fetchall():
            schedules.setdefault(user_id, []).append(
                (
                    valid_from,
                    [parse_iso_duration_seconds(v) for v in days],
                    global_state if state == 'GLOBAL' else state,
                    global_works if works is None else works,
                )
            )
    return schedules


def schedule_for(schedules: dict[int, list[tuple]], user_id: int, day: date) -> tuple | None:
    versions = schedules.get(user_id, [])
    for version in reversed(versions):
        if version[0] is None or version[0] <= day:
            return version
    return None


def standard_seconds_for(schedules: dict[int, list[tuple]], user_id: int, day: date, public_holidays: set[date]) -> int | None:
    """Contracted seconds on `day` from the working_time version in effect, 0 on a public holiday. Returns None if the user has no working_time row at all."""
    applicable = schedule_for(schedules, user_id, day)
    if applicable is None:
        return None
    _, day_seconds, state, works_on_holiday = applicable
    if state != 'NONE' and not works_on_holiday and day in public_holidays:
        return 0
    return day_seconds[day.weekday()]


def should_seconds(planned: int, absent_share: float, overtime_reduction_seconds: int) -> float:
    """Zeiterfassung's WorkingTimeCalendar.shouldWorkingHours for one day with single-day absence rows: absences and company closures remove their share of the planned hours, an overtime reduction removes its hours if the day still has capacity left."""
    if planned <= 0:
        return 0
    capacity = max(0.0, 1 - absent_share)
    reduction = overtime_reduction_seconds if capacity > 0 else 0
    return max(planned * capacity - reduction, 0)


def get_uv_token() -> str:
    data = urlencode(
        {
            'grant_type': 'password',
            'client_id': UV_OIDC_CLIENT_ID,
            'client_secret': UV_OIDC_CLIENT_SECRET,
            'username': SYNC_BOT_USERNAME,
            'password': SYNC_BOT_PASSWORD,
            'scope': 'openid profile email',
        }
    ).encode()
    with urlopen(Request(KEYCLOAK_TOKEN_URL, data=data), timeout=15) as response:
        return json.load(response)['access_token']


def get_public_holidays(token: str, person_id: int, start: date, end_exclusive: date) -> set[date]:
    query = urlencode({'from': start.isoformat(), 'to': (end_exclusive - timedelta(days=1)).isoformat()})
    request = Request(f'{UV_BASE_URL}/api/persons/{person_id}/public-holidays?{query}', headers={'Authorization': f'Bearer {token}'})
    with urlopen(request, timeout=30) as response:
        days = json.load(response)['publicHolidays']
    holidays = set()
    for item in days:
        day = date.fromisoformat(item['date'])
        if not start <= day < end_exclusive or item['absencePeriodName'] != 'FULL':
            raise ValueError(f'Unexpected public holiday for person {person_id}: {item!r}')
        holidays.add(day)
    return holidays


def get_uv_holiday_states(conn) -> tuple[str, dict[int, list[tuple]]]:
    with conn.cursor() as cur:
        cur.execute('SELECT federal_state FROM settings WHERE tenant_id = %s', (UV_TENANT_ID,))
        settings = cur.fetchall()
        if len(settings) != 1 or not settings[0][0]:
            raise RuntimeError('Urlaubsverwaltung global public holiday settings are missing or ambiguous')
        cur.execute(
            """SELECT person_id, valid_from, federal_state_override
               FROM working_time WHERE tenant_id = %s ORDER BY person_id, valid_from ASC NULLS FIRST""",
            (UV_TENANT_ID,),
        )
        states = {}
        for person_id, valid_from, state in cur.fetchall():
            states.setdefault(person_id, []).append((valid_from, state))
    return settings[0][0], states


def validate_holiday_states(zf_schedule: tuple, uv_states: list[tuple], uv_global: str, day: date, person_id: int) -> None:
    _, _, zf_state, works_on_holiday = zf_schedule
    if works_on_holiday or zf_state == 'NONE':
        return
    for valid_from, state in reversed(uv_states):
        if valid_from is None or valid_from <= day:
            uv_state = state or uv_global
            if uv_state != zf_state:
                raise RuntimeError(f'Public holiday state mismatch for Urlaubsverwaltung person {person_id} on {day}: Zeiterfassung={zf_state}, Urlaubsverwaltung={uv_state}')
            return
    raise RuntimeError(f'No Urlaubsverwaltung working-time holiday settings for person {person_id} on {day}')


def zf_connect():
    conn = psycopg2.connect(
        host=ZF_DB_HOST,
        port=ZF_DB_PORT,
        dbname=ZF_DB_NAME,
        user=ZF_DB_USER,
        password=ZF_DB_PASSWORD,
    )
    with conn.cursor() as cur:
        cur.execute('SET app.tenant_id TO %s', (ZF_TENANT_ID,))
    return conn


def uv_connect():
    return psycopg2.connect(
        host=UV_DB_HOST,
        port=UV_DB_PORT,
        dbname=UV_DB_NAME,
        user=UV_DB_USER,
        password=UV_DB_PASSWORD,
    )


def build_user_maps(zf_conn, uv_conn) -> dict[str, tuple[int, int, str]]:
    """Returns ZF tenant_user.uuid → (UV person.id, ZF tenant_user.id, email for logging), restricted to users that exist in both systems and are allowed to accrue overtime per Zeiterfassung's own overtime_account.allowed flag (defaults to true when no row exists for a user, matching the column's DB default).

    Both apps store the Keycloak subject on login (Urlaubsverwaltung person.username, Zeiterfassung tenant_user.uuid), which survives email changes. Email is only the fallback for people who haven't logged in to Urlaubsverwaltung yet; ambiguous emails are not used.
    tenant_user.id (bigint) is separate from tenant_user.uuid (used as time_entry.owner) - working_time.user_id references the bigint id, so both are needed.
    """
    with zf_conn.cursor() as cur:
        cur.execute(
            """
            SELECT tu.uuid, tu.id, lower(trim(tu.email))
            FROM tenant_user tu
            LEFT JOIN overtime_account oa
                ON oa.user_id = tu.id AND oa.tenant_id = %s
            WHERE tu.tenant_id = %s
              AND tu.status IN ('ACTIVE', 'UNKNOWN')
              AND tu.deleted_at IS NULL
              AND COALESCE(oa.allowed, true) = true
            """,
            (ZF_TENANT_ID, ZF_TENANT_ID),
        )
        zf_users = cur.fetchall()

    with uv_conn.cursor() as cur:
        cur.execute('SELECT id, username, lower(trim(email)) FROM person WHERE tenant_id = %s', (UV_TENANT_ID,))
        uv_people = cur.fetchall()

    uv_by_username = {username: person_id for person_id, username, _ in uv_people if username}
    uv_by_email: dict[str, int] = {}
    ambiguous_emails = set()
    for person_id, _, email in uv_people:
        if email:
            if email in uv_by_email:
                ambiguous_emails.add(email)
            uv_by_email[email] = person_id

    users: dict[str, tuple[int, int, str]] = {}
    owner_by_person: dict[int, str] = {}
    for uuid, zf_user_id, email in zf_users:
        person_id = uv_by_username.get(uuid)
        if person_id is None and email and email not in ambiguous_emails:
            person_id = uv_by_email.get(email)
        if person_id is None:
            continue
        if person_id in owner_by_person:
            raise RuntimeError(f'Urlaubsverwaltung person {person_id} matches Zeiterfassung users {owner_by_person[person_id]} and {uuid}')
        owner_by_person[person_id] = uuid
        users[uuid] = (person_id, zf_user_id, email or uuid)
    return users


def describe_skipped_users(zf_conn, skipped_days: dict[str, int]) -> list[tuple[str, str, int]]:
    """Returns (reason, email or uuid, day count) for every owner whose worked days were skipped."""
    with zf_conn.cursor() as cur:
        cur.execute(
            """
            SELECT tu.uuid, lower(tu.email), tu.status, tu.deleted_at IS NOT NULL, COALESCE(oa.allowed, true)
            FROM tenant_user tu
            LEFT JOIN overtime_account oa
                ON oa.user_id = tu.id AND oa.tenant_id = tu.tenant_id
            WHERE tu.tenant_id = %s
            """,
            (ZF_TENANT_ID,),
        )
        users = {row[0]: row[1:] for row in cur.fetchall()}

    result = []
    for uuid, days in skipped_days.items():
        if uuid not in users:
            result.append(('not found in Zeiterfassung', uuid, days))
            continue
        email, status, deleted, allowed = users[uuid]
        if deleted or status not in ('ACTIVE', 'UNKNOWN'):
            reason = 'not active in Zeiterfassung'
        elif not allowed:
            reason = 'overtime disabled in Zeiterfassung'
        else:
            reason = 'no matching Urlaubsverwaltung person'
        result.append((reason, email or uuid, days))
    return sorted(result)


def build_absence_shares(zf_conn, window_start: date, window_end_exclusive: date, owners: list[str]) -> tuple[dict, dict, dict, set]:
    """Returns ((owner_uuid, day) → share, day → share, (owner_uuid, day) → overtime reduction seconds, owners with multi-day overtime reductions).

    Shares are 0.5 for a half day and 1.0 for a full day, for personal absences and company closures. The absence sync writes one row per day, so an overtime reduction row carries exactly that day's share (absence.overtime_hours stores seconds). A multi-day reduction row (e.g. from Zeiterfassung's own RabbitMQ integration) would have to be distributed like WorkingTimeCalendar does across days outside the window, so its owner is reported instead.
    absence.start_date/end_date are timestamps without time zone holding UTC midnight; company_vacation uses timestamptz.
    """
    personal: dict[tuple[str, date], float] = {}
    company: dict[date, float] = {}
    reductions: dict[tuple[str, date], int] = {}
    multi_day_reduction_owners: set[str] = set()
    with zf_conn.cursor() as cur:
        cur.execute(
            """
            SELECT user_id, start_date::date, end_date::date, day_length::text, type_category, overtime_hours FROM absence
            WHERE tenant_id = %(t)s AND user_id = ANY(%(owners)s)
              AND end_date::date >= %(a)s AND start_date::date < %(b)s
            UNION ALL
            SELECT NULL, (start_date AT TIME ZONE 'UTC')::date, (end_date AT TIME ZONE 'UTC')::date,
                   day_length::text, NULL, NULL FROM company_vacation
            WHERE tenant_id = %(t)s AND (end_date AT TIME ZONE 'UTC')::date >= %(a)s
              AND (start_date AT TIME ZONE 'UTC')::date < %(b)s
            """,
            {'t': ZF_TENANT_ID, 'a': window_start, 'b': window_end_exclusive, 'owners': owners},
        )
        for owner, start, end, day_length, category, overtime_seconds in cur.fetchall():
            if category == 'OVERTIME':
                if start != end:
                    multi_day_reduction_owners.add(owner)
                elif window_start <= start < window_end_exclusive:
                    reductions[(owner, start)] = reductions.get((owner, start), 0) + (overtime_seconds or 0)
                continue
            if day_length not in ('FULL', 'MORNING', 'NOON'):
                raise ValueError(f'Unexpected absence day length: {day_length!r}')
            share = 1.0 if day_length == 'FULL' else 0.5
            day = max(start, window_start)
            while day <= end and day < window_end_exclusive:
                if owner is None:
                    company[day] = company.get(day, 0) + share
                else:
                    personal[(owner, day)] = personal.get((owner, day), 0) + share
                day += timedelta(days=1)
    return personal, company, reductions, multi_day_reduction_owners


def get_first_entry_days(zf_conn, owners: list[str]) -> dict[str, date]:
    """Returns owner uuid → local date of that person's first time entry ever."""
    with zf_conn.cursor() as cur:
        cur.execute(
            'SELECT owner, (min(start) AT TIME ZONE %s)::date FROM time_entry WHERE tenant_id = %s AND owner = ANY(%s) GROUP BY owner',
            (str(ZF_TIMEZONE), ZF_TENANT_ID, owners),
        )
        return dict(cur.fetchall())


def get_subtract_breaks_since(zf_conn) -> datetime | None:
    """Mirrors WorkDurationCalculationService: entries starting at or after the returned instant have overlapping breaks subtracted, earlier ones only count work entries. None means breaks are never subtracted.

    Without a settings row Zeiterfassung subtracts overlapping breaks for every entry; enabled without a timestamp falls back to not subtracting.
    """
    with zf_conn.cursor() as cur:
        cur.execute('SELECT enabled, enabled_timestamp FROM settings_subtract_break_from_time_entry WHERE tenant_id = %s', (ZF_TENANT_ID,))
        row = cur.fetchone()
    if row is None:
        return datetime.min.replace(tzinfo=UTC)
    enabled, enabled_timestamp = row
    return enabled_timestamp if enabled else None


def work_seconds(entries: list[tuple[datetime, datetime, bool]], subtract_overlapping_breaks: bool) -> float:
    """Zeiterfassung's SimpleWorkDurationCalculator (sum of work entries, breaks ignored) or OverlappingBreakCalculator (sum of work entries minus the parts of merged breaks that overlap them)."""
    work = [(start, end) for start, end, is_break in entries if not is_break]
    total = sum((end - start).total_seconds() for start, end in work)
    if not subtract_overlapping_breaks:
        return total

    merged: list[list[datetime]] = []
    for start, end in sorted((start, end) for start, end, is_break in entries if is_break):
        if merged and not merged[-1][1] < start:
            merged[-1][1] = max(merged[-1][1], end)
        else:
            merged.append([start, end])
    overlap = sum(
        (min(work_end, break_end) - max(work_start, break_start)).total_seconds() for work_start, work_end in work for break_start, break_end in merged if min(work_end, break_end) > max(work_start, break_start)
    )
    return total - overlap


def get_worked_seconds_per_user_per_day(zf_conn, window_start: date, window_end_exclusive: date) -> dict[tuple[str, date], int]:
    """Net worked seconds per owner (tenant_user.uuid) per calendar day, calculated like Zeiterfassung's own day view (TimeEntryDayServiceImpl).

    Groups by the local calendar date of `start` in Europe/Berlin, matching UserSettingsProviderImpl.zoneId() (a fixed value in the Java app, not user-configurable there).
    Break rows (is_break = true) are handled per the tenant's "subtract break from time entry" setting - see get_subtract_breaks_since.
    """
    # window_start/window_end_exclusive are Berlin-local calendar dates (see main()); combining them with ZF_TIMEZONE gets the correct UTC instant instead of assuming UTC midnight == Berlin midnight
    window_start_ts = datetime.combine(window_start, datetime.min.time(), tzinfo=ZF_TIMEZONE)
    window_end_ts = datetime.combine(window_end_exclusive, datetime.min.time(), tzinfo=ZF_TIMEZONE)
    subtract_since = get_subtract_breaks_since(zf_conn)

    entries_by_day: dict[tuple[str, date], list[tuple[datetime, datetime, bool]]] = {}
    with zf_conn.cursor() as cur:
        cur.execute(
            'SELECT owner, start, "end", is_break FROM time_entry WHERE tenant_id = %s AND start >= %s AND start < %s',
            (ZF_TENANT_ID, window_start_ts, window_end_ts),
        )
        for owner, start, end, is_break in cur.fetchall():
            entries_by_day.setdefault((owner, start.astimezone(ZF_TIMEZONE).date()), []).append((start, end, bool(is_break)))

    worked = {}
    for key, entries in entries_by_day.items():
        if subtract_since is None:
            seconds = work_seconds(entries, False)
        else:
            seconds = work_seconds([e for e in entries if e[0] < subtract_since], False) + work_seconds([e for e in entries if e[0] >= subtract_since], True)
        worked[key] = round(seconds)
    return worked


def to_uv_hours(seconds: float) -> float:
    """Urlaubsverwaltung's DurationConverter reads overtime.duration as hours rounded to whole minutes, so values are written with the same precision."""
    return round(seconds / 60) / 60


def write_overtime(uv_conn, values: dict[tuple[int, date], float], protected: set[tuple[int, date]], first_days: dict[int, date], start: date, end: date, today: date) -> None:
    """Reconcile external single-day rows in one transaction; preserve manual and multi-day rows. Unchanged rows are not rewritten, so last_modification_date keeps the date of the last real change."""
    if not first_days:
        return
    with uv_conn.cursor() as cur:
        if not DRY_RUN:
            cur.execute('SELECT pg_advisory_xact_lock(hashtext(%s), hashtext(%s))', ('zf-uv-overtime-sync', UV_TENANT_ID))
        cur.execute(
            """
            SELECT person_id, start_date, id, duration FROM overtime
            WHERE tenant_id = %s AND person_id = ANY(%s) AND external = true
              AND start_date = end_date AND start_date >= %s AND start_date < %s
            """,
            (UV_TENANT_ID, list(first_days), start, end),
        )
        existing = {}
        for person_id, day, row_id, duration in cur.fetchall():
            key = (person_id, day)
            if key in existing:
                raise RuntimeError(f'Duplicate external overtime rows for person {person_id} on {day}; no overtime was written')
            existing[key] = (row_id, duration)

        updates = [(existing[key][0], delta, today) for key, delta in values.items() if key in existing and abs(existing[key][1] - delta) > 1e-9]
        inserts = [(UV_TENANT_ID, person_id, day, day, delta, today) for (person_id, day), delta in values.items() if (person_id, day) not in existing]
        deletes = [row[0] for key, row in existing.items() if key[1] >= first_days[key[0]] and key not in values and key not in protected]
        if DRY_RUN:
            log.info('DRY RUN: would insert %d, update %d and delete %d external overtime row(s)', len(inserts), len(updates), len(deletes))
            return
        if updates:
            execute_values(
                cur,
                """
                UPDATE overtime AS o SET duration = v.duration, last_modification_date = v.modified
                FROM (VALUES %s) AS v(id, duration, modified) WHERE o.id = v.id
                """,
                updates,
                template='(%s::bigint, %s::double precision, %s::date)',
                page_size=1000,
            )
        if inserts:
            execute_values(
                cur,
                """
                INSERT INTO overtime (id, tenant_id, person_id, start_date, end_date, duration, external, last_modification_date)
                VALUES %s
                """,
                inserts,
                template="(nextval('overtime_id_seq'), %s, %s, %s, %s, %s, true, %s)",
                page_size=1000,
            )
        if deletes:
            cur.execute('DELETE FROM overtime WHERE id = ANY(%s)', (deletes,))
    uv_conn.commit()
    log.info('Overtime sync done: %d inserted, %d updated, %d deleted, %d unchanged', len(inserts), len(updates), len(deletes), len(existing) - len(updates) - len(deletes))


def main() -> int:
    if SYNC_MIN_DAYS_AGO < 0 or SYNC_WINDOW_PAST_DAYS < 0:
        raise ValueError('Sync window settings cannot be negative')
    today = datetime.now(ZF_TIMEZONE).date()
    window_end_exclusive = today - timedelta(days=SYNC_MIN_DAYS_AGO)
    window_start = today - timedelta(days=SYNC_WINDOW_PAST_DAYS)
    if window_start >= window_end_exclusive:
        log.info('Nothing to sync (window is empty).')
        return 0

    exit_code = 0
    zf_conn = zf_connect()
    uv_conn = uv_connect()
    try:
        users = build_user_maps(zf_conn, uv_conn)
        log.info('Matched %d user(s) present in both systems', len(users))

        schedules = build_working_time_schedules(zf_conn)
        owners = list(users)
        personal_absences, company_closures, reductions, multi_day_reduction_owners = build_absence_shares(zf_conn, window_start, window_end_exclusive, owners)
        worked_seconds = get_worked_seconds_per_user_per_day(zf_conn, window_start, window_end_exclusive)
        log.info('Found worked time for %d (user, day) combination(s) in the sync window', len(worked_seconds))

        first_entry_days = get_first_entry_days(zf_conn, owners)
        uv_global_state, uv_states = get_uv_holiday_states(uv_conn)
        token = get_uv_token()
        holidays_by_owner = {}
        for owner, (person_id, zf_user_id, _) in users.items():
            if owner not in first_entry_days:
                continue
            day = max(window_start, first_entry_days[owner])
            needs_holidays = False
            while day < window_end_exclusive:
                schedule = schedule_for(schedules, zf_user_id, day)
                if schedule is not None:
                    validate_holiday_states(schedule, uv_states.get(person_id, []), uv_global_state, day, person_id)
                    needs_holidays |= schedule[2] != 'NONE' and not schedule[3]
                day += timedelta(days=1)
            holidays_by_owner[owner] = get_public_holidays(token, person_id, window_start, window_end_exclusive) if needs_holidays else set()

        # Days whose existing Urlaubsverwaltung value must be kept because it can't be recalculated safely
        protected = set()
        for owner in multi_day_reduction_owners & set(first_entry_days):
            person_id, _, label = users[owner]
            log.error('Skipped %s: multi-day overtime reduction overlaps the sync window; its daily shares cannot be determined safely', label)
            day = window_start
            while day < window_end_exclusive:
                protected.add((person_id, day))
                day += timedelta(days=1)
            exit_code = 1

        # Add days without any time entry where the person should have worked.
        missing = 0
        missing_schedule_days = 0
        for owner, (person_id, zf_user_id, _) in users.items():
            if owner not in first_entry_days or owner in multi_day_reduction_owners:
                continue
            day = max(window_start, first_entry_days[owner])
            while day < window_end_exclusive:
                standard_seconds = standard_seconds_for(schedules, zf_user_id, day, holidays_by_owner[owner])
                if standard_seconds is None:
                    protected.add((person_id, day))
                    missing_schedule_days += 1
                elif (owner, day) not in worked_seconds:
                    share = personal_absences.get((owner, day), 0) + company_closures.get(day, 0)
                    if should_seconds(standard_seconds, share, reductions.get((owner, day), 0)) > 0:
                        worked_seconds[(owner, day)] = 0
                        missing += 1
                day += timedelta(days=1)
        log.info('Added %d (user, day) combination(s) without a time entry', missing)
        if missing_schedule_days:
            log.warning('Preserved existing overtime for %d day(s) without a Zeiterfassung working-time schedule', missing_schedule_days)

        skipped_no_schedule = 0
        skipped_days_by_owner: dict[str, int] = {}
        values = {}

        for (owner, day), seconds in worked_seconds.items():
            if owner not in users:
                skipped_days_by_owner[owner] = skipped_days_by_owner.get(owner, 0) + 1
                continue
            person_id, zf_user_id, label = users[owner]
            if owner in multi_day_reduction_owners:
                continue

            standard_seconds = standard_seconds_for(schedules, zf_user_id, day, holidays_by_owner[owner])
            if standard_seconds is None:
                log.warning('No working_time schedule for %s, skipping day %s', label, day)
                skipped_no_schedule += 1
                protected.add((person_id, day))
                continue

            share = personal_absences.get((owner, day), 0) + company_closures.get(day, 0)
            hours_delta = to_uv_hours(seconds - should_seconds(standard_seconds, share, reductions.get((owner, day), 0)))
            if DRY_RUN:
                log.info('DRY RUN %s %s %+.2f h', label, day, hours_delta)

            values[(person_id, day)] = hours_delta

        for reason, who, days in describe_skipped_users(zf_conn, skipped_days_by_owner):
            # Disabled overtime is intentional, so it is not a warning
            level = logging.INFO if reason == 'overtime disabled in Zeiterfassung' else logging.WARNING
            log.log(level, 'Skipped %d day(s) for %s: %s', days, who, reason)
        if skipped_no_schedule:
            log.warning('Skipped %d (user, day) combination(s) with no working_time schedule', skipped_no_schedule)

        first_days = {person_id: first_entry_days[owner] for owner, (person_id, _, _) in users.items() if first_entry_days.get(owner, date.max) < window_end_exclusive}
        write_overtime(uv_conn, values, protected, first_days, window_start, window_end_exclusive, today)
    finally:
        zf_conn.close()
        uv_conn.close()

    return exit_code


if __name__ == '__main__':
    sys.exit(main())
