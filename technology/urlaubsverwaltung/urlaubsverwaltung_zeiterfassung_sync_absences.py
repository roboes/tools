## Urlaubsverwaltung → Zeiterfassung Sync Absences
# Last update: 2026-12-31

"""
Polls Urlaubsverwaltung's REST API for absences and company closures and writes them to Zeiterfassung's Postgres `absence` and `company_vacation` tables.

Set DRY_RUN=1 to log every value and run all writes inside transactions that are rolled back, so nothing is changed.

Requires: pip install requests psycopg2-binary
"""

import json
import logging
import os
import re
import sys
from datetime import UTC, date, datetime, time, timedelta

import psycopg2
import requests
from psycopg2.extras import execute_values
from requests.adapters import HTTPAdapter
from urllib3.util.retry import Retry

logging.basicConfig(level=logging.INFO, format='%(asctime)s %(levelname)s %(message)s')
log = logging.getLogger('uv-zf-sync')

# Settings

# Urlaubsverwaltung REST API (source)
UV_BASE_URL = os.environ['UV_BASE_URL'].rstrip('/')
KEYCLOAK_TOKEN_URL = os.environ['KEYCLOAK_TOKEN_URL']
UV_OIDC_CLIENT_ID = os.environ['UV_OIDC_CLIENT_ID']
UV_OIDC_CLIENT_SECRET = os.environ['UV_OIDC_CLIENT_SECRET']
SYNC_BOT_USERNAME = os.environ['SYNC_BOT_USERNAME']
SYNC_BOT_PASSWORD = os.environ['SYNC_BOT_PASSWORD']

# Zeiterfassung database (destination)
ZF_DB_HOST = os.environ.get('ZF_DB_HOST', 'localhost')
ZF_DB_PORT = int(os.environ.get('ZF_DB_PORT', '5433'))
ZF_DB_NAME = os.environ['ZF_DB_NAME']
ZF_DB_USER = os.environ['ZF_DB_USER']
ZF_DB_PASSWORD = os.environ['ZF_DB_PASSWORD']
ZF_TENANT_ID = os.environ.get('ZF_TENANT_ID', 'default')

# Sync window
SYNC_WINDOW_PAST_DAYS = int(os.environ.get('SYNC_WINDOW_PAST_DAYS', '45'))
SYNC_WINDOW_FUTURE_DAYS = int(os.environ.get('SYNC_WINDOW_FUTURE_DAYS', '120'))
DRY_RUN = os.environ.get('DRY_RUN', '') == '1'

# Urlaubsverwaltung rejects absence and company-closure requests longer than this (DateLimits.MAXIMUM_REQUESTED_DURATION)
UV_MAX_REQUEST_DAYS = 1098

# Urlaubsverwaltung's absences endpoint returns pending requests too (AbsenceServiceImpl.getOpenAbsences: vacation WAITING/TEMPORARY_ALLOWED, sick note SUBMITTED which the API reports as WAITING), so this filter is what restricts the sync to approved/final records, not a redundant check. Rejected/cancelled/revoked requests are not returned at all - they simply stop appearing in the response
# TEMPORARY_ALLOWED (one of two required approvals given, two-stage approval) intentionally excluded - same as WAITING, it isn't a final decision yet
UV_SYNCABLE_VACATION_STATUSES = {'ALLOWED', 'ALLOWED_CANCELLATION_REQUESTED'}

UV_SYNCABLE_SICK_STATUSES = {'ACTIVE'}

# Separate namespace from Zeiterfassung's RabbitMQ company-vacation source IDs.
ZF_CLOSURE_SOURCE_PREFIX = 'uv-zf-closure-'

# Urlaubsverwaltung DayLength name → Zeiterfassung DayLength name (see absence/DayLength.java). Identical today; kept as an explicit map so a future rename on either side fails loudly here instead of silently mismatching day lengths
UV_DAYLENGTH_TO_ZF = {
    'FULL': 'FULL',
    'MORNING': 'MORNING',
    'NOON': 'NOON',
}

# Urlaubsverwaltung absence category (VacationCategory / SickNoteCategory) → Zeiterfassung absence_type.category
UV_CATEGORY_TO_ZF_CATEGORY = {
    'HOLIDAY': 'HOLIDAY',
    'SPECIALLEAVE': 'SPECIALLEAVE',
    'UNPAIDLEAVE': 'UNPAIDLEAVE',
    'OVERTIME': 'OVERTIME',
    'OTHER': 'OTHER',
    'SICK_NOTE': 'SICK',
    'SICK_NOTE_CHILD': 'SICK',
}
ZF_SYNCED_CATEGORIES = sorted(set(UV_CATEGORY_TO_ZF_CATEGORY.values()))

# Real Urlaubsverwaltung type IDs with known labels and colors. Unknown type IDs of the other categories are registered with the generic label of their category by write_absences.
# Zeiterfassung ignores absence_type for SICK (fixed label and red color), the SICK rows only document the IDs.
# absence.overtime_hours is a misleading column name - it stores seconds (Duration.ofSeconds in Zeiterfassung's AbsenceWriteEntity), confirmed against source
ZF_ABSENCE_TYPE_UPSERTS = [
    # (type_source_id, category, color, {locale: label})
    (10000, 'HOLIDAY', 'YELLOW', {'de': 'Urlaub', 'en': 'Vacation'}),
    (10001, 'SPECIALLEAVE', 'YELLOW', {'de': 'Sonderurlaub', 'en': 'Special leave'}),
    (10002, 'UNPAIDLEAVE', 'YELLOW', {'de': 'Unbezahlter Urlaub', 'en': 'Unpaid leave'}),
    (10003, 'OVERTIME', 'YELLOW', {'de': 'Überstundenabbau', 'en': 'Overtime reduction'}),
    (10007, 'OTHER', 'CYAN', {'de': 'Bezahlte Freistellung', 'en': 'Paid leave'}),
    (10016, 'HOLIDAY', 'CYAN', {'de': 'Betriebsurlaub', 'en': 'Company vacation'}),
    (2002, 'SICK', 'RED', {'de': 'Krank', 'en': 'Sick'}),
    (2003, 'SICK', 'RED', {'de': 'Kind krank', 'en': 'Child sick'}),
]

# The absences API returns a type's ID and category but not its label or color
ZF_GENERIC_TYPE_LABELS = {
    'HOLIDAY': {'de': 'Urlaub', 'en': 'Vacation'},
    'SPECIALLEAVE': {'de': 'Sonderurlaub', 'en': 'Special leave'},
    'UNPAIDLEAVE': {'de': 'Unbezahlter Urlaub', 'en': 'Unpaid leave'},
    'OVERTIME': {'de': 'Überstundenabbau', 'en': 'Overtime reduction'},
    'OTHER': {'de': 'Sonstige Abwesenheit', 'en': 'Other absence'},
}

_ISO_DURATION_RE = re.compile(r'^PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d+)?)S)?$')


def parse_iso_duration_seconds(value: str) -> int:
    """Parses java.time.Duration strings as Urlaubsverwaltung serializes them (PT4H, PT7H30M, PT0S, PT0.5S)."""
    m = _ISO_DURATION_RE.match(value)
    if not m or value == 'PT':
        raise ValueError(f'Unexpected duration format: {value!r}')
    h, mi, s = m.groups()
    return round(int(h or 0) * 3600 + int(mi or 0) * 60 + float(s or 0))


def source_id_for(person_id: int, day: date) -> int:
    """No shared numeric id exists between the two systems for a single absent day, so person id + calendar day (e.g. 4220261231) is used as a stable, deterministic source id instead. The 8-digit date suffix keeps every person's ids in their own numeric range."""
    return person_id * 100_000_000 + int(day.strftime('%Y%m%d'))


class UvClient:
    """Urlaubsverwaltung REST client: reuses one connection, retries transient gateway errors and renews the short-lived Keycloak token once on 401."""

    def __init__(self) -> None:
        retry = Retry(total=3, backoff_factor=1, status_forcelist=(502, 503, 504), allowed_methods=frozenset({'GET', 'POST'}))
        self.session = requests.Session()
        self.session.mount('http://', HTTPAdapter(max_retries=retry))
        self.session.mount('https://', HTTPAdapter(max_retries=retry))
        self.token: str | None = None

    def renew_token(self) -> None:
        resp = self.session.post(
            KEYCLOAK_TOKEN_URL,
            data={
                'grant_type': 'password',
                'client_id': UV_OIDC_CLIENT_ID,
                'client_secret': UV_OIDC_CLIENT_SECRET,
                'username': SYNC_BOT_USERNAME,
                'password': SYNC_BOT_PASSWORD,
                'scope': 'openid profile email',
            },
            timeout=15,
        )
        resp.raise_for_status()
        self.token = resp.json()['access_token']

    def get(self, path: str, params: dict | None = None) -> dict:
        if self.token is None:
            self.renew_token()
        for attempt in range(2):
            resp = self.session.get(f'{UV_BASE_URL}{path}', params=params, headers={'Authorization': f'Bearer {self.token}'}, timeout=30)
            if resp.status_code == 401 and attempt == 0:
                self.renew_token()
                continue
            resp.raise_for_status()
            return resp.json()
        raise AssertionError('unreachable')


def get_uv_persons(uv: UvClient) -> list[dict]:
    return uv.get('/api/persons', {'active': 'true'})['persons']


def get_uv_absences(uv: UvClient, person_id: int, start: date, end: date) -> list[dict]:
    absences = uv.get(
        f'/api/persons/{person_id}/absences',
        {'from': start.isoformat(), 'to': end.isoformat(), 'absence-types': 'vacation,sick_note'},
    )['absences']

    def is_syncable(a: dict) -> bool:
        if a.get('absenceType') == 'SICK_NOTE':
            return a.get('status') in UV_SYNCABLE_SICK_STATUSES
        return a.get('status') in UV_SYNCABLE_VACATION_STATUSES

    return [a for a in absences if is_syncable(a)]


def merge_day_lengths(first: str, second: str) -> str:
    return 'FULL' if 'FULL' in (first, second) or {first, second} == {'MORNING', 'NOON'} else first


def get_uv_company_closures(uv: UvClient, start: date, end: date) -> list[tuple[date, str]]:
    closures: dict[date, str] = {}
    for closure in uv.get('/api/company-closures', {'from': start.isoformat(), 'to': end.isoformat()})['companyClosures']:
        day = date.fromisoformat(closure['date'])
        day_length = UV_DAYLENGTH_TO_ZF.get(closure['absencePeriodName'])
        if not start <= day <= end or day_length is None:
            raise ValueError(f'Unexpected company closure: {closure!r}')
        # A morning and an afternoon closure on the same date close the whole day
        closures[day] = merge_day_lengths(closures[day], day_length) if day in closures else day_length
    return sorted(closures.items())


def get_uv_overtime_reduction_shares(uv: UvClient, person_id: int, application_id: int) -> dict[date, int]:
    """Seconds of overtime reduction per day of an OVERTIME application.

    `duration` is the total of the whole application, `durationShares` divides it across its days. Each synced row covers one day, so it must carry that day's share - storing the total on every day row multiplies the reduction by the number of days.
    """
    body = uv.get(f'/api/persons/{person_id}/absences/{application_id}/overtime')
    if 'durationShares' not in body:
        raise RuntimeError(f'Urlaubsverwaltung returned no durationShares for overtime application {application_id}; update Urlaubsverwaltung or adapt the sync')
    return {date.fromisoformat(share['date']): parse_iso_duration_seconds(share['duration']) for share in body['durationShares']}


def zf_connect():
    """Opens a Zeiterfassung Postgres connection with the tenant session variable its own RLS policies require."""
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


def build_email_to_zf_user_id_map(conn) -> dict[str, str]:
    """Maps email → Zeiterfassung tenant_user.uuid (the OIDC subject, used as absence.user_id).

    Matching by email only works because both apps authenticate against the same Keycloak realm (Urlaubsverwaltung's API does not expose the OIDC subject).
    If a person's email changes in one app but not the other, they stop matching until realigned. Emails used by more than one user are skipped.
    """
    with conn.cursor() as cur:
        cur.execute(
            "SELECT lower(trim(email)), uuid FROM tenant_user WHERE tenant_id = %s AND status IN ('ACTIVE', 'UNKNOWN') AND deleted_at IS NULL AND email IS NOT NULL",
            (ZF_TENANT_ID,),
        )
        result: dict[str, str] = {}
        ambiguous: set[str] = set()
        for email, uuid in cur.fetchall():
            if email in result:
                ambiguous.add(email)
            result[email] = uuid
    for email in ambiguous:
        del result[email]
        log.warning('Skipping ambiguous Zeiterfassung email %s', email)
    return result


def sync_company_closures(conn, closures: list[tuple[date, str]], start: date, end: date) -> None:
    """Replace only this script's company-vacation rows within the fetched window."""

    def utc_midnight(day: date) -> datetime:
        return datetime.combine(day, time.min, tzinfo=UTC)

    with conn.cursor() as cur:
        if closures:
            cur.execute(
                """
                SELECT cv.source_id, d FROM company_vacation cv
                JOIN unnest(%s::timestamptz[]) AS d ON cv.start_date <= d AND cv.end_date >= d
                WHERE cv.tenant_id = %s AND cv.source_id NOT LIKE %s
                LIMIT 1
                """,
                ([utc_midnight(day) for day, _ in closures], ZF_TENANT_ID, ZF_CLOSURE_SOURCE_PREFIX + '%'),
            )
            existing = cur.fetchone()
            if existing:
                raise RuntimeError(f'Company closure on {existing[1]:%Y-%m-%d} overlaps another Zeiterfassung company vacation ({existing[0]}). Disable the other sync or resolve the overlap before retrying.')

        cur.execute(
            """
            DELETE FROM company_vacation
            WHERE tenant_id = %s AND source_id LIKE %s
              AND start_date >= %s AND start_date < %s
            """,
            (ZF_TENANT_ID, ZF_CLOSURE_SOURCE_PREFIX + '%', utc_midnight(start), utc_midnight(end + timedelta(days=1))),
        )
        if closures:
            execute_values(
                cur,
                'INSERT INTO company_vacation (id, tenant_id, source_id, start_date, end_date, day_length) VALUES %s',
                [(ZF_TENANT_ID, ZF_CLOSURE_SOURCE_PREFIX + day.isoformat(), utc_midnight(day), utc_midnight(day), day_length) for day, day_length in closures],
                template="(nextval('company_vacation_seq'), %s, %s, %s, %s, %s)",
            )


def ensure_absence_types(cur, used_types: dict[int, str]) -> None:
    """Upserts the configured absence_type rows and registers every other non-SICK type about to be written - Zeiterfassung silently drops an absence whose type_source_id isn't registered.

    Zeiterfassung looks types up by source_id alone (AbsenceServiceImpl.toAbsences collects them into a map keyed by source_id), so one source_id registered under two categories breaks its absence views. That case stops the sync instead of being written.
    """
    for source_id, category, color, labels in ZF_ABSENCE_TYPE_UPSERTS:
        cur.execute(
            """
            INSERT INTO absence_type (tenant_id, id, category, source_id, color, label_by_locale)
            VALUES (%s, nextval('absence_type_seq'), %s, %s, %s, %s)
            ON CONFLICT (tenant_id, source_id, category)
            DO UPDATE SET color = EXCLUDED.color, label_by_locale = EXCLUDED.label_by_locale
            """,
            (ZF_TENANT_ID, category, source_id, color, json.dumps(labels)),
        )

    cur.execute('SELECT source_id, category FROM absence_type WHERE tenant_id = %s', (ZF_TENANT_ID,))
    registered: dict[int, set[str]] = {}
    for source_id, category in cur.fetchall():
        registered.setdefault(source_id, set()).add(category)

    conflicts = {source_id: categories for source_id, categories in registered.items() if len(categories) > 1}
    conflicts.update({source_id: registered[source_id] | {category} for source_id, category in used_types.items() if registered.get(source_id, {category}) != {category}})
    if conflicts:
        raise RuntimeError(f'Absence type source IDs registered with more than one category in Zeiterfassung: {conflicts}. Fix absence_type (and ZF_ABSENCE_TYPE_UPSERTS) before retrying.')

    missing = sorted((source_id, category) for source_id, category in used_types.items() if source_id not in registered)
    if missing:
        execute_values(
            cur,
            'INSERT INTO absence_type (tenant_id, id, category, source_id, color, label_by_locale) VALUES %s',
            [(ZF_TENANT_ID, category, source_id, json.dumps(ZF_GENERIC_TYPE_LABELS[category])) for source_id, category in missing],
            template="(%s, nextval('absence_type_seq'), %s, %s, 'YELLOW', %s)",
        )
        log.info('Registered absence types with generic labels: %s', missing)


def write_absences(conn, rows: list[tuple], zf_user_id_by_person: dict[int, str], window_start: date, window_end: date) -> tuple[int, int]:
    """Upserts `rows` and deletes rows this script previously wrote that no longer appear in Urlaubsverwaltung's response (cancelled or shortened leave), in one transaction.

    rows: (source_id, user_id, start_date, end_date, day_length, type_category, type_source_id, overtime_seconds)

    Relies on the UC_ABSENCE unique constraint (tenant_id, source_id, type_category) that Zeiterfassung's own migrations create - see changelog-1.6.2-add-absence-source-id.xml and changelog-1.6.5-add-absence-type-source-id.xml.
    The cleanup is restricted to each matched person's own source-id range inside the window, so it never touches rows from a different source - the RabbitMQ consumer's sourceId is Urlaubsverwaltung's real application id, not person_id+date.
    """
    used_types: dict[int, str] = {}
    for row in rows:
        category, type_id = row[5], row[6]
        if category == 'SICK':
            continue
        if type(type_id) is not int or type_id <= 0:
            raise ValueError(f'Urlaubsverwaltung returned an approved {category} absence without a valid typeId')
        if used_types.setdefault(type_id, category) != category:
            raise RuntimeError(f'Urlaubsverwaltung reported type {type_id} with categories {used_types[type_id]} and {category}')

    with conn.cursor() as cur:
        ensure_absence_types(cur, used_types)

        if rows:
            execute_values(
                cur,
                """
                INSERT INTO absence (
                    id, tenant_id, source_id, user_id, start_date, end_date,
                    day_length, type_category, type_source_id, overtime_hours
                )
                VALUES %s
                ON CONFLICT (tenant_id, source_id, type_category)
                DO UPDATE SET
                    user_id = EXCLUDED.user_id,
                    start_date = EXCLUDED.start_date,
                    end_date = EXCLUDED.end_date,
                    day_length = EXCLUDED.day_length,
                    type_source_id = EXCLUDED.type_source_id,
                    overtime_hours = EXCLUDED.overtime_hours
                WHERE (absence.user_id, absence.start_date, absence.end_date, absence.day_length, absence.type_source_id, absence.overtime_hours)
                      IS DISTINCT FROM
                      (EXCLUDED.user_id, EXCLUDED.start_date, EXCLUDED.end_date, EXCLUDED.day_length, EXCLUDED.type_source_id, EXCLUDED.overtime_hours)
                """,
                [(ZF_TENANT_ID,) + row for row in rows],
                template="(nextval('absence_seq'), %s, %s, %s, %s, %s, %s, %s, %s, %s)",
                page_size=1000,
            )

        persons = list(zf_user_id_by_person.items())
        cur.execute(
            """
            DELETE FROM absence a
            USING unnest(%s::text[], %s::bigint[], %s::bigint[]) AS p(user_id, first_id, last_id)
            WHERE a.tenant_id = %s AND a.user_id = p.user_id
              AND a.source_id BETWEEN p.first_id AND p.last_id
              AND a.type_category = ANY(%s)
              AND NOT EXISTS (
                  SELECT 1 FROM unnest(%s::bigint[], %s::text[]) AS k(source_id, category)
                  WHERE k.source_id = a.source_id AND k.category = a.type_category
              )
            """,
            (
                [user_id for _, user_id in persons],
                [source_id_for(person_id, window_start) for person_id, _ in persons],
                [source_id_for(person_id, window_end) for person_id, _ in persons],
                ZF_TENANT_ID,
                ZF_SYNCED_CATEGORIES,
                [row[0] for row in rows],
                [row[5] for row in rows],
            ),
        )
        deleted = cur.rowcount
    return len(rows), deleted


def finish(conn) -> None:
    if DRY_RUN:
        conn.rollback()
        log.info('DRY RUN: changes rolled back')
    else:
        conn.commit()


def main() -> int:
    if SYNC_WINDOW_PAST_DAYS < 0 or SYNC_WINDOW_FUTURE_DAYS < 0 or SYNC_WINDOW_PAST_DAYS + SYNC_WINDOW_FUTURE_DAYS > UV_MAX_REQUEST_DAYS:
        raise ValueError(f'Sync window settings must not be negative and must not exceed {UV_MAX_REQUEST_DAYS} days in total')
    today = datetime.now().astimezone().date()
    window_start = today - timedelta(days=SYNC_WINDOW_PAST_DAYS)
    window_end = today + timedelta(days=SYNC_WINDOW_FUTURE_DAYS)

    uv = UvClient()
    log.info('Fetching Urlaubsverwaltung token for sync-bot...')
    uv.renew_token()

    log.info('Fetching Urlaubsverwaltung company closures...')
    closures = get_uv_company_closures(uv, window_start, window_end)

    log.info('Fetching active persons from Urlaubsverwaltung...')
    persons = get_uv_persons(uv)
    log.info('Found %d active person(s) in Urlaubsverwaltung', len(persons))

    conn = zf_connect()
    try:
        sync_company_closures(conn, closures, window_start, window_end)
        if DRY_RUN:
            for day, day_length in closures:
                log.info('DRY RUN closure %s %s', day, day_length)
        finish(conn)
        log.info('Synced %d company closure day(s) into Zeiterfassung', len(closures))

        email_to_user_id = build_email_to_zf_user_id_map(conn)
        log.info('Loaded %d Zeiterfassung user(s) for email matching', len(email_to_user_id))

        bot_email = SYNC_BOT_USERNAME.strip().lower()
        skipped_no_match = set()
        matched_persons = []
        for person in persons:
            email = (person.get('email') or '').strip().lower()
            zf_user_id = email_to_user_id.get(email)
            if zf_user_id:
                matched_persons.append((person, zf_user_id))
            elif email and email != bot_email:
                skipped_no_match.add(email)
        if skipped_no_match:
            log.warning(
                'Skipped %d Urlaubsverwaltung person(s) with no matching Zeiterfassung user by email: %s',
                len(skipped_no_match),
                ', '.join(sorted(skipped_no_match)),
            )

        # (person_id, day, category) → row; two half-day absences of one category on the same day share a source id, so they are merged into one row
        merged: dict[tuple[int, date, str], list] = {}
        overtime_shares: dict[int, dict[date, int]] = {}

        for person, zf_user_id in matched_persons:
            for absence in get_uv_absences(uv, person['id'], window_start, window_end):
                category = UV_CATEGORY_TO_ZF_CATEGORY.get(absence.get('category'))
                day_length = UV_DAYLENGTH_TO_ZF.get(absence.get('absent'))
                if not category or not day_length:
                    log.warning(
                        'Unmapped absence for person %s on %s: absenceType=%s category=%s absent=%s',
                        person['id'],
                        absence.get('date'),
                        absence.get('absenceType'),
                        absence.get('category'),
                        absence.get('absent'),
                    )
                    continue

                absence_day = date.fromisoformat(absence['date'])
                overtime_seconds = None
                if category == 'OVERTIME':
                    if absence['id'] not in overtime_shares:
                        overtime_shares[absence['id']] = get_uv_overtime_reduction_shares(uv, person['id'], absence['id'])
                    shares = overtime_shares[absence['id']]
                    if absence_day not in shares:
                        log.warning('No overtime reduction share for application %s on %s, using 0', absence['id'], absence_day)
                    overtime_seconds = shares.get(absence_day, 0)

                key = (person['id'], absence_day, category)
                row = merged.get(key)
                if row is None:
                    merged[key] = [source_id_for(person['id'], absence_day), zf_user_id, absence_day, absence_day, day_length, category, absence.get('typeId'), overtime_seconds]
                    continue
                row[4] = merge_day_lengths(row[4], day_length)
                if overtime_seconds is not None:
                    row[7] = (row[7] or 0) + overtime_seconds
                if row[6] != absence.get('typeId'):
                    log.warning('Person %s has %s absences of types %s and %s on %s; keeping type %s', person['id'], category, row[6], absence.get('typeId'), absence_day, row[6])

        rows = [tuple(row) for row in merged.values()]
        if DRY_RUN:
            for _, zf_user_id, day, _, day_length, category, type_id, overtime_seconds in sorted(rows, key=lambda r: (r[1], r[2], r[5])):
                log.info('DRY RUN absence %s %s %s %s type=%s overtime_seconds=%s', zf_user_id, day, category, day_length, type_id, overtime_seconds)
        upserted, deleted = write_absences(conn, rows, {person['id']: zf_user_id for person, zf_user_id in matched_persons}, window_start, window_end)
        finish(conn)
        log.info('Synced %d absence day(s) into Zeiterfassung', upserted)
        if deleted:
            log.info('Deleted %d orphaned absence day(s) no longer present in Urlaubsverwaltung', deleted)

    finally:
        conn.close()

    return 0


if __name__ == '__main__':
    sys.exit(main())
