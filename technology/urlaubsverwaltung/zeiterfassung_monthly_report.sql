-- sqlfluff:dialect:postgres

WITH report_parameters AS (
    SELECT
        :'from'::date AS date_from,
        :'to'::date AS date_to,
        lower(:'email') AS email
),

selected_user AS (
    SELECT
        tenant_user.id,
        tenant_user.uuid,
        tenant_user.tenant_id,
        tenant_user.given_name || ' ' || tenant_user.family_name AS name
    FROM tenant_user
    INNER JOIN report_parameters ON lower(tenant_user.email) = report_parameters.email
),

-- Days of the period, extended to cover overtime reductions that cross its edges (their hours are spread over all their days).
calendar_range AS (
    SELECT
        least(report_parameters.date_from, min(absence.start_date::date)) AS calendar_from,
        greatest(report_parameters.date_to, max(absence.end_date::date)) AS calendar_to
    FROM report_parameters
    LEFT JOIN selected_user ON true
    LEFT JOIN absence
        ON
            selected_user.uuid = absence.user_id AND absence.type_category = 'OVERTIME'
            AND absence.end_date::date >= report_parameters.date_from AND absence.start_date::date <= report_parameters.date_to
    GROUP BY report_parameters.date_from, report_parameters.date_to
),

calendar_days AS (
    SELECT
        selected_user.id,
        selected_user.uuid,
        selected_user.tenant_id,
        calendar_date::date AS day
    FROM selected_user, calendar_range,
        generate_series(calendar_range.calendar_from, calendar_range.calendar_to, interval '1 day') AS calendar_date
),

global_holiday_settings AS (
    SELECT
        coalesce((
            SELECT settings_federal_state.federal_state
            FROM settings_federal_state
            INNER JOIN selected_user ON settings_federal_state.tenant_id = selected_user.tenant_id
        ), 'NONE') AS federal_state,
        coalesce((
            SELECT settings_federal_state.works_on_public_holiday
            FROM settings_federal_state
            INNER JOIN selected_user ON settings_federal_state.tenant_id = selected_user.tenant_id
        ), false) AS works_on_public_holiday
),

-- Working-time version in effect per day (NULL valid_from = first version); no version at all = 0 hours, like ZF's default.
working_time_per_day AS (
    SELECT
        calendar_days.*,
        current_version.federal_state,
        current_version.works_on_public_holiday,
        (ARRAY[
            current_version.monday, current_version.tuesday, current_version.wednesday, current_version.thursday,
            current_version.friday, current_version.saturday, current_version.sunday
        ])[extract(ISODOW FROM calendar_days.day)] AS duration
    FROM calendar_days
    LEFT JOIN LATERAL (
        SELECT working_time.* FROM working_time
        WHERE
            working_time.user_id = calendar_days.id
            AND (working_time.valid_from IS null OR working_time.valid_from <= calendar_days.day)
        ORDER BY working_time.valid_from DESC NULLS LAST
        LIMIT 1
    ) AS current_version ON true
),

calendar_years AS (
    SELECT generate_series(extract(YEAR FROM calendar_from)::int, extract(YEAR FROM calendar_to)::int) AS year_number
    FROM calendar_range
),

easter_sundays AS (  -- anonymous Gregorian algorithm
    SELECT
        year_number,
        make_date(
            year_number,
            (epact + weekday_offset - 7 * correction + 114) / 31,
            (epact + weekday_offset - 7 * correction + 114) % 31 + 1
        ) AS easter_date
    FROM (
        SELECT
            year_number,
            epact,
            weekday_offset,
            (golden_number + 11 * epact + 22 * weekday_offset) / 451 AS correction
        FROM (
            SELECT
                year_number,
                golden_number,
                epact,
                (32 + 2 * century_remainder + 2 * (year_of_century / 4) - epact - year_of_century % 4) % 7 AS weekday_offset
            FROM (
                SELECT
                    year_number,
                    golden_number,
                    year_of_century,
                    century_remainder,
                    (19 * golden_number + century - century / 4 - (century - (century + 8) / 25 + 1) / 3 + 15) % 30 AS epact
                FROM (SELECT
                    year_number,
                    year_number % 19 AS golden_number,
                    year_number / 100 AS century,
                    year_number % 100 AS year_of_century,
                    (year_number / 100) % 4 AS century_remainder
                FROM calendar_years) AS year_parts
            ) AS epact_step
        ) AS weekday_step
    ) AS correction_step
),

-- kind F = fixed month/day, E = days after Easter Sunday, B = Buss- und Bettag; states = LIKE patterns of ZF's FederalState, NULL = all of Germany
holiday_rules (kind, month_number, day_number, valid_from, valid_to, states) AS (
    VALUES
        ('F', 1, 1, null, null, null::text[]), ('F', 5, 1, null, null, null), ('F', 10, 3, null, null, null),
        ('F', 12, 25, null, null, null), ('F', 12, 26, null, null, null), ('F', 10, 31, 2017, 2017, null),
        ('E', 0, -2, null, null, null), ('E', 0, 1, null, null, null), ('E', 0, 39, null, null, null), ('E', 0, 50, null, null, null),
        ('F', 1, 6, null, null, '{GERMANY_BADEN_WUERTTEMBERG,GERMANY_BAYERN%}'), ('F', 1, 6, 1993, null, '{GERMANY_SACHSEN_ANHALT}'),
        ('F', 3, 8, 2019, null, '{GERMANY_BERLIN}'), ('F', 3, 8, 2023, null, '{GERMANY_MECKLENBURG_VORPOMMERN}'),
        ('F', 5, 8, 2020, 2020, '{GERMANY_BERLIN}'), ('F', 5, 8, 2025, 2025, '{GERMANY_BERLIN}'), ('F', 6, 17, 2028, 2028, '{GERMANY_BERLIN}'),
        ('E', 0, 0, 1991, null, '{GERMANY_BRANDENBURG}'), ('E', 0, 49, 1991, null, '{GERMANY_BRANDENBURG}'),
        ('E', 0, 60, null, null, '{GERMANY_BADEN_WUERTTEMBERG,GERMANY_BAYERN%,GERMANY_HESSEN,GERMANY_NORDRHEIN_WESTFALEN,GERMANY_RHEINLAND_PFALZ,GERMANY_SAARLAND}'),
        ('F', 8, 8, null, null, '{GERMANY_BAYERN_AUGSBURG}'),
        ('F', 8, 15, null, null, '{GERMANY_SAARLAND,GERMANY_BAYERN_MUENCHEN,GERMANY_BAYERN_AUGSBURG,GERMANY_BAYERN_WUERZBURG,GERMANY_BAYERN_REGENSBURG,GERMANY_BAYERN_INGOLSTADT}'),
        ('F', 9, 20, 2019, null, '{GERMANY_THUERINGEN}'),
        ('F', 10, 31, 1990, null, '{GERMANY_BRANDENBURG,GERMANY_MECKLENBURG_VORPOMMERN,GERMANY_SACHSEN,GERMANY_SACHSEN_ANHALT,GERMANY_THUERINGEN}'),
        ('F', 10, 31, 2018, null, '{GERMANY_SCHLESWIG_HOLSTEIN,GERMANY_HAMBURG,GERMANY_BREMEN,GERMANY_NIEDERSACHSEN}'),
        ('F', 11, 1, null, null, '{GERMANY_BADEN_WUERTTEMBERG,GERMANY_BAYERN%,GERMANY_NORDRHEIN_WESTFALEN,GERMANY_RHEINLAND_PFALZ,GERMANY_SAARLAND}'),
        ('B', 0, 0, 1995, null, '{GERMANY_SACHSEN}')
),

public_holidays AS (
    SELECT
        CASE holiday_rules.kind
            WHEN 'F' THEN make_date(easter_sundays.year_number, holiday_rules.month_number, holiday_rules.day_number)
            WHEN 'E' THEN easter_sundays.easter_date + holiday_rules.day_number
            ELSE
                make_date(easter_sundays.year_number, 11, 22)
                - ((extract(ISODOW FROM make_date(easter_sundays.year_number, 11, 22))::int + 4) % 7)
        END AS day,
        holiday_rules.states
    FROM holiday_rules
    INNER JOIN easter_sundays
        ON easter_sundays.year_number BETWEEN coalesce(holiday_rules.valid_from, 0) AND coalesce(holiday_rules.valid_to, 9999)
),

-- Federal state and holiday setting per day: the working-time version overrides the global setting.
effective_settings_per_day AS (
    SELECT
        working_time_per_day.*,
        CASE
            WHEN coalesce(working_time_per_day.federal_state, 'GLOBAL') = 'GLOBAL' THEN global_holiday_settings.federal_state
            ELSE working_time_per_day.federal_state
        END AS state,
        coalesce(working_time_per_day.works_on_public_holiday, global_holiday_settings.works_on_public_holiday) AS works
    FROM working_time_per_day
    CROSS JOIN global_holiday_settings
),

planned_time AS (
    SELECT
        settings.id,
        settings.uuid,
        settings.tenant_id,
        settings.day,
        CASE
            WHEN
                settings.state <> 'NONE' AND NOT settings.works
                AND EXISTS (
                    SELECT 1 FROM public_holidays
                    WHERE
                        public_holidays.day = settings.day
                        AND (public_holidays.states IS null OR settings.state LIKE any(public_holidays.states))
                )
                THEN 0
            ELSE coalesce(extract(EPOCH FROM settings.duration::interval), 0)
        END AS planned_seconds
    FROM effective_settings_per_day AS settings
),

-- One row per absence (or company closure) per day it covers.
absence_days AS (
    SELECT
        absence.id AS absence_id,
        calendar_days.day,
        absence.day_length::text AS day_length,
        absence.type_category::text AS category,
        absence.overtime_hours
    FROM absence
    INNER JOIN calendar_days
        ON
            absence.user_id = calendar_days.uuid
            AND calendar_days.day BETWEEN absence.start_date::date AND absence.end_date::date
    UNION ALL
    SELECT
        null AS absence_id,
        calendar_days.day,
        company_vacation.day_length::text AS day_length,
        'COMPANY_VACATION' AS category,
        null AS overtime_hours
    FROM company_vacation
    INNER JOIN calendar_days
        ON
            company_vacation.tenant_id = calendar_days.tenant_id
            AND calendar_days.day BETWEEN (company_vacation.start_date AT TIME ZONE 'Europe/Berlin')::date
            AND (company_vacation.end_date AT TIME ZONE 'Europe/Berlin')::date
),

day_status AS (
    SELECT
        planned_time.day,
        planned_time.planned_seconds,
        bool_or(absence_days.day_length = 'FULL' AND absence_days.category IS DISTINCT FROM 'OVERTIME') AS full_absent,
        count(*) FILTER (
            WHERE absence_days.day_length IN ('MORNING', 'NOON') AND absence_days.category IS DISTINCT FROM 'OVERTIME'
        ) AS half_absences,
        greatest(0, 1 - coalesce(
            sum(CASE WHEN absence_days.day_length = 'FULL' THEN 1 ELSE 0.5 END)
            FILTER (WHERE absence_days.category IS DISTINCT FROM 'OVERTIME'),
            0
        )) AS capacity
    FROM planned_time
    LEFT JOIN absence_days ON planned_time.day = absence_days.day
    GROUP BY planned_time.day, planned_time.planned_seconds
),

-- Overtime reduction hours (stored in seconds) are spread over the absence's days in proportion to each day's remaining capacity.
overtime_reductions AS (
    SELECT
        absence_days.day,
        sum(
            CASE
                WHEN effective.days > 0
                    THEN floor(floor(absence_days.overtime_hours * 1000.0 / effective.days) * day_status.capacity) / 1000
                ELSE 0
            END
        ) AS reduction_seconds
    FROM absence_days
    INNER JOIN day_status ON absence_days.day = day_status.day
    INNER JOIN
        LATERAL (
            SELECT sum(other_status.capacity) FILTER (WHERE other_status.planned_seconds > 0) AS days
            FROM absence_days AS other_days
            INNER JOIN day_status AS other_status ON other_days.day = other_status.day
            WHERE other_days.absence_id = absence_days.absence_id
        ) AS effective
        ON true
    WHERE absence_days.category = 'OVERTIME'
    GROUP BY absence_days.day
),

target_time AS (
    SELECT
        day_status.day,
        CASE
            WHEN day_status.full_absent THEN 0
            ELSE greatest(
                day_status.planned_seconds
                - day_status.half_absences * day_status.planned_seconds / 2
                - coalesce(overtime_reductions.reduction_seconds, 0),
                0
            )
        END AS should_seconds
    FROM day_status
    LEFT JOIN overtime_reductions ON day_status.day = overtime_reductions.day
),

-- Entries starting at or after `since` have overlapping breaks subtracted; NULL = never.
break_subtraction_setting AS (
    SELECT CASE
        WHEN NOT EXISTS (
            SELECT 1 FROM settings_subtract_break_from_time_entry AS setting
            INNER JOIN selected_user ON setting.tenant_id = selected_user.tenant_id
        ) THEN '-infinity'::timestamptz
        ELSE (
            SELECT CASE WHEN setting.enabled THEN setting.enabled_timestamp END
            FROM settings_subtract_break_from_time_entry AS setting
            INNER JOIN selected_user ON setting.tenant_id = selected_user.tenant_id
        )
    END AS since
),

period_entries AS (
    SELECT
        (time_entry.start AT TIME ZONE 'Europe/Berlin')::date AS day,
        time_entry.start,
        time_entry."end",
        coalesce(time_entry.is_break, false) AS is_break,
        coalesce(time_entry.start >= break_subtraction_setting.since, false) AS subtract
    FROM time_entry
    INNER JOIN selected_user ON time_entry.owner = selected_user.uuid
    CROSS JOIN break_subtraction_setting, report_parameters
    WHERE
        time_entry.start >= report_parameters.date_from::timestamp AT TIME ZONE 'Europe/Berlin'
        AND time_entry.start < (report_parameters.date_to + 1)::timestamp AT TIME ZONE 'Europe/Berlin'
),

-- Merge overlapping / touching breaks per day (only those whose overlap is subtracted).
break_groups AS (
    SELECT
        day,
        start,
        "end",
        sum(new_group) OVER (PARTITION BY day ORDER BY start, "end") AS group_number
    FROM (SELECT
        day,
        start,
        "end",
        CASE
            WHEN start <= max("end") OVER (PARTITION BY day ORDER BY start, "end" ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING)
                THEN 0
            ELSE 1
        END AS new_group
    FROM period_entries
    WHERE is_break AND subtract) AS flagged_breaks
),

merged_breaks AS (
    SELECT
        day,
        min(start) AS start,
        max("end") AS "end"
    FROM break_groups
    GROUP BY day, group_number
),

worked_time AS (
    SELECT
        work_entry.day,
        sum(extract(EPOCH FROM work_entry."end" - work_entry.start)) - coalesce(sum(break_overlap.overlap_seconds), 0) AS worked_seconds
    FROM period_entries AS work_entry
    LEFT JOIN LATERAL (
        SELECT
            sum(extract(
                EPOCH FROM
                least(work_entry."end", merged_breaks."end") - greatest(work_entry.start, merged_breaks.start)
            )) AS overlap_seconds
        FROM merged_breaks
        WHERE
            work_entry.subtract AND merged_breaks.day = work_entry.day
            AND least(work_entry."end", merged_breaks."end") > greatest(work_entry.start, merged_breaks.start)
    ) AS break_overlap ON true
    WHERE NOT work_entry.is_break
    GROUP BY work_entry.day
),

monthly_totals AS (
    SELECT
        date_trunc('month', target_time.day)::date AS month,
        sum(target_time.should_seconds) AS should_seconds,
        sum(coalesce(worked_time.worked_seconds, 0)) AS worked_seconds
    FROM target_time
    CROSS JOIN report_parameters
    LEFT JOIN worked_time ON target_time.day = worked_time.day
    WHERE target_time.day BETWEEN report_parameters.date_from AND report_parameters.date_to
    GROUP BY rollup (date_trunc('month', target_time.day))
)

SELECT
    (SELECT selected_user.name FROM selected_user) AS person,
    coalesce(to_char(month, 'YYYY-MM'), 'Total') AS month,
    to_char(floor(should_seconds / 3600), 'FM9999900') || ':' || to_char(floor(should_seconds / 60)::bigint % 60, 'FM00') AS should,
    to_char(floor(worked_seconds / 3600), 'FM9999900') || ':' || to_char(floor(worked_seconds / 60)::bigint % 60, 'FM00') AS worked,
    CASE WHEN worked_seconds < should_seconds THEN '-' ELSE '+' END
    || to_char(floor(abs(worked_seconds - should_seconds) / 3600), 'FM9999900') || ':'
    || to_char(floor(abs(worked_seconds - should_seconds) / 60)::bigint % 60, 'FM00') AS saldo
FROM monthly_totals
ORDER BY month NULLS LAST;
