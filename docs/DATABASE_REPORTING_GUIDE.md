# MIAV Database and Reporting Guide

For the administrator. It explains how the data is laid out, what to watch for, and gives ready-made SQL queries you can run and adapt.

- Database engine: MySQL 8.0 (database name `miav_system`).
- Schema read from the live server on 6 December 2026. Row counts change daily, so run `SELECT COUNT(*)` rather than trusting numbers in this document.
- Everything here is **read-only**. Only run `SELECT` (or `WITH ... SELECT`) queries.

---

## 1. Safety rules

1. Use a **read-only** database login for reporting, never the application's own login.
2. Never run `INSERT`, `UPDATE`, `DELETE`, `DROP`, `ALTER` or `TRUNCATE` on the live database.
3. Always put `LIMIT` on a list query (for example `LIMIT 1000`) until you know how big it is.
4. Do not select or export these columns: `employees.password`, `employees.remember_token`, `employees.salary`, the emergency-contact and address columns of `employees`, or `personal_access_tokens`.
5. If an AI gives you a query, read it first. It must start with `SELECT` or `WITH`.

---

## 2. How the data fits together

```text
clients ──< pos_terminals >── (region is plain text on the terminal)
                │
                ├──< technician_visits   one row per terminal per visit (the table reports use)
                │         └─ technician_id ──> employees (the technician)
                │
                ├──< visit_terminals >── visits    the visit as the tablet saved it
                │                                   (visits.employee_id ──> employees)
                ├──< tickets
                ├──< terminal_transaction_stats    monthly transaction counts per terminal
                ├──< terminal_site_assignments     where a terminal has been deployed over time
                └──< report_exceptions             reasons recorded for non-visits in contract reports

clients ──< projects        clients ──< job_assignments >── technician_id ──> employees
```

Plain English:

- **`pos_terminals`** is the estate: one row per terminal.
- **`technician_visits`** is the table to report from. The tablet saves a visit; the system copies it here, one row per terminal visited, with the status, issues and corrective action.
- **`visits`** and **`visit_terminals`** hold the same visits in the tablet's own shape. Use them only if you need fields that `technician_visits` lacks, such as the new contact details or signature.
- **`employees`** holds technicians and staff. Join it only for names.

---

## 3. Things that catch people out

1. **A terminal can be visited more than once.** To count terminals, take each terminal's **latest visit**. Counting rows counts visits. Every query below uses the "latest visit" block for this reason.
2. **Issues and corrective actions are lists stored as one text value**, for example `Merchant Not Located, Merchant Closed`. A plain `GROUP BY` produces one bar for the combination. The queries below split the list so each item is counted once.
3. **`technician_visits.issues_found` is a JSON column holding a JSON string**, so it looks like `"Merchant Closed"` with quotes. Use `JSON_UNQUOTE(issues_found)` to get plain text.
4. **Two status columns describe the outcome of a visit:**
   - `terminal_status`: the technician's choice as written: Working, Not Working, Not Found, Denied Access, Not Visited.
   - `terminal_status_during_visit`: the same thing normalised: active, inactive, not_found, access_denied, relocated, replaced.
5. **`pos_terminals.status` is `unseen` for every terminal.** The terminal's real state comes from its latest visit, or from `pos_terminals.current_status` (null, active, inactive, not_found, no_access).
6. **Discovered terminals** (found on site, not on the original list) have `source = 'field_discovery'` and **no region**. The original list has `source = 'office'`.
7. **Expected coverage** means original-list terminals only, so exclude discovered ones.
8. **Time zones.** `visit_date`, `started_at`, `ended_at` and `visits.completed_at` hold **local Harare time**. `created_at` and `updated_at` are UTC. Filter visits by `visit_date`.
9. **`technician_visits.visit_id` is text** (the `visits.id` as a string). Compare with `CAST(visits.id AS CHAR)` if you join to `visits`.
10. **Wording is not controlled for issues.** The same problem can be spelled several ways (for example "Merchant Relocated" and "Device relocated"). Counts split accordingly.
11. **Several tables can be empty** (tickets, projects, job assignments, transaction statistics). Their queries are included for when they are used.
12. **Regions** on terminals are text: Harare, Bulawayo, Mashonaland West, Mashonaland East, Mashonaland Central, Manicaland, Midlands, Masvingo, Matabeleland North, Matabeleland South.

### Value lists

| Column | Values |
|---|---|
| `pos_terminals.source` | `office`, `field_discovery` |
| `pos_terminals.current_status` | null, `active`, `inactive`, `not_found`, `no_access` |
| `pos_terminals.lifecycle_status` | `deployed`, `collected`, `retired` |
| `pos_terminals.terminal_model` | VX, X990, VX675, VX520, Ingenico ZSS, Ingenico SIS (plus a few misspellings) |
| `technician_visits.terminal_status` | Working, Not Working, Not Found, Denied Access, Not Visited |
| `technician_visits.terminal_status_during_visit` | `active`, `inactive`, `not_found`, `relocated`, `replaced`, `access_denied` |
| `technician_visits.terminal_condition` | `good`, `fair`, `poor`, `damaged` |
| `technician_visits.outcome` | `completed`, `partial`, `terminal_not_found`, `could_not_access_site`, `terminal_relocated`, `successful`, `failed`, `rescheduled`, `cancelled`, `parts_required`, `reschedule` |
| Corrective action choices | Resolved, No action needed, Collected, Follow-up needed, Replacement needed, Replaced (older records may say "To collect device") |
| Issue choices seen so far | Merchant Not Located, No issues, Missing Device, Merchant Relocated, Merchant Closed, Not In Use, Returned to Bank, Device relocated, Hardware Fault, Technical Issues, Returned to HQ, Denied access |
| `tickets.status` | `open`, `in_progress`, `on_hold`, `pending`, `resolved`, `closed`, `cancelled` |
| `tickets.priority` | `low`, `medium`, `high`, `urgent`, `critical` |
| `job_assignments.status` | `assigned`, `in_progress`, `completed`, `cancelled`, `reassigned` |
| `projects.status` | `planning`, `active`, `paused`, `completed`, `cancelled`, `closed`, `on_hold` |

---

## 4. Schema to give an AI

Paste this block, plus section 3, into the AI when you ask for a query. Columns with sensitive data are left out on purpose.

```text
Database: MySQL 8.0, read-only reporting. Only SELECT / WITH ... SELECT allowed.

pos_terminals            -- one row per terminal (the estate)
  id bigint PK
  terminal_id varchar UNIQUE            -- the terminal code
  merchant_id varchar, merchant_name varchar
  client_id bigint -> clients.id
  merchant_contact_person varchar, merchant_phone varchar, merchant_email varchar
  physical_address text
  region varchar                         -- text, e.g. 'Harare'
  region_id bigint, city varchar, province varchar, area varchar, business_type varchar
  installation_date date
  terminal_model varchar, serial_number varchar
  monthly_transaction_target int
  status enum('active','offline','maintenance','faulty','decommissioned','unseen')   -- always 'unseen'
  lifecycle_status enum('deployed','collected','retired')
  current_status varchar                 -- null | active | inactive | not_found | no_access
  source varchar                         -- 'office' (original list) | 'field_discovery' (found on site)
  coordinates json                       -- {"latitude": .., "longitude": ..}
  last_service_date date, next_service_due date
  created_at timestamp (UTC), updated_at timestamp (UTC)

technician_visits        -- one row per terminal per visit; the table to report from
  id bigint PK
  visit_id varchar UNIQUE                -- visits.id as text
  technician_id bigint -> employees.id
  pos_terminal_id bigint -> pos_terminals.id
  client_id bigint -> clients.id
  job_assignment_id bigint
  status enum('open','in_progress','closed')
  outcome enum('successful','failed','partial','rescheduled','cancelled','completed',
               'could_not_access_site','parts_required','reschedule','terminal_not_found','terminal_relocated')
  site_visited tinyint(1), non_visit_reason text, non_activation_reason text
  escalation_owner_id bigint, escalation_owner_name varchar
  visit_date timestamp                   -- LOCAL Harare time; filter visits by this
  started_at timestamp, ended_at timestamp, duration_minutes int
  terminal_status varchar                -- Working | Not Working | Not Found | Denied Access | Not Visited
  terminal_status_during_visit enum('active','inactive','not_found','relocated','replaced','access_denied')
  terminal_condition enum('good','fair','poor','damaged')
  issues_found json                      -- a JSON string; comma-separated list, use JSON_UNQUOTE()
  corrective_action text                 -- comma-separated list
  condition_notes text, visit_summary text, recommended_next_action text, notes text, comments text
  merchant_feedback text, technician_feedback text
  latitude decimal(10,8), longitude decimal(11,8), gps_accuracy_m int
  merchant_sign_off_name varchar, merchant_signature_path varchar
  photos json, photos_count int, other_terminals_found json
  serial_snapshot varchar, device_type_snapshot varchar, merchant_id_snapshot varchar, address_snapshot text
  created_at timestamp (UTC), updated_at timestamp (UTC)

visits                   -- the visit as the tablet saved it
  id bigint PK, merchant_id varchar, merchant_name varchar
  employee_id bigint -> employees.id, assignment_id varchar
  completed_at datetime (local Harare time)
  site_visited tinyint(1), non_visit_reason text, non_activation_reason text
  escalation_owner_id bigint, escalation_owner_name varchar
  contact_person varchar, phone_number varchar
  new_contact_person varchar, new_phone_number varchar, new_physical_address varchar
  visit_summary text, action_points text      -- action_points = the issues found
  terminal_comments text                      -- terminal_comments = the corrective action
  condition_notes text, latitude decimal, longitude decimal
  evidence json, other_terminals_found json, terminal json
  created_at, updated_at

visit_terminals          -- the terminal recorded on a visit
  id bigint PK, visit_id bigint -> visits.id, terminal_id bigint -> pos_terminals.id
  status varchar        -- Working | Not Working | Not Found | Denied Access | Not Visited
  state varchar         -- ACTIVE | INACTIVE | N/A
  condition varchar     -- Good | Fair | Bad | N/A
  serial_number varchar, terminal_model varchar, device_type varchar, comments text
  created_at, updated_at

clients
  id bigint PK, name varchar, company_name varchar, client_code varchar
  region varchar, industry varchar, city varchar
  contact_person varchar, contact_email varchar, email varchar, phone varchar
  status enum('active','inactive','prospect','lost'), priority enum('high','medium','low')
  contract_start_date date, contract_end_date date, monthly_transaction_target int
  created_at, updated_at

regions                  -- (terminals keep their region as text, not a link)
  id bigint PK, name varchar, description text

employees                -- sensitive columns deliberately left out
  id bigint PK, employee_number varchar, first_name varchar, last_name varchar
  department varchar, position varchar, department_id bigint, manager_id bigint
  status enum('active','inactive','suspended'), hire_date date

tickets
  id bigint PK, ticket_id varchar UNIQUE, ticket_type enum('pos_terminal','internal')
  technician_id bigint -> employees.id, pos_terminal_id bigint -> pos_terminals.id, client_id bigint -> clients.id
  issue_type varchar, priority enum('low','medium','high','urgent','critical')
  title varchar, description text
  status enum('open','in_progress','on_hold','pending','resolved','closed','cancelled')
  assigned_to bigint -> employees.id, resolution text
  resolved_at datetime, created_at timestamp (UTC), updated_at timestamp

job_assignments
  id bigint PK, assignment_id varchar UNIQUE
  technician_id bigint -> employees.id, region_id bigint -> regions.id, client_id bigint -> clients.id
  project_id bigint, pos_terminals json     -- list of terminal ids on the job
  scheduled_date date, service_type varchar
  priority enum('low','normal','high','emergency')
  status enum('assigned','in_progress','completed','cancelled','reassigned')
  actual_start_time datetime, actual_end_time datetime, completed_date date
  created_at, updated_at

projects
  id bigint PK, project_code varchar UNIQUE, project_name varchar, client_id bigint -> clients.id
  project_type varchar
  status enum('planning','active','paused','completed','cancelled','closed','on_hold')
  priority enum('low','normal','high','emergency')
  start_date date, end_date date, estimated_terminals_count int, actual_terminals_count int
  completion_percentage decimal(5,2), budget decimal(12,2)
  created_at, updated_at

terminal_transaction_stats    -- supplied monthly by the client
  id bigint PK, pos_terminal_id bigint -> pos_terminals.id, terminal_code varchar
  period_start date, period_end date
  transactions_count int, transactions_value decimal(15,2), target_count int

terminal_site_assignments     -- where a terminal has been deployed
  id bigint PK, pos_terminal_id bigint -> pos_terminals.id, client_id bigint
  merchant_id varchar, merchant_name varchar, physical_address text, city varchar, region varchar
  started_at datetime, ended_at datetime, ended_reason enum('collected','migrated','retired')
  replaced_by_terminal_id bigint
```

---

## 5. How to run the queries

Use MySQL Workbench, DBeaver, or phpMyAdmin with the read-only login. Run the filter block first, then any one report below **in the same session**. Every report copes with empty filters, so `NULL` means "no filter".

```sql
-- 0. Set your filters (run this first)
SET @client_id = NULL;          -- or a client id, for example 1
SET @region    = NULL;          -- or 'Harare'
SET @from_date = NULL;          -- or '2026-11-17'
SET @to_date   = NULL;          -- or '2026-11-23' (this day is included)
```

Each report that counts visited terminals starts with the same "latest visit per terminal" block. It is repeated so any query can be copied on its own.

---

## 6. Coverage: expected, discovered, visited

```sql
-- 1. Expected coverage: original-list terminals (excludes discovered)
SELECT COUNT(*) AS expected_terminals
FROM pos_terminals pt
WHERE (pt.source IS NULL OR pt.source <> 'field_discovery')
  AND (@client_id IS NULL OR pt.client_id = @client_id)
  AND (@region    IS NULL OR pt.region    = @region);
```

```sql
-- 2. Expected coverage by region, with a total row
SELECT IF(GROUPING(pt.region) = 1, 'ALL REGIONS', COALESCE(pt.region, '(no region)')) AS region,
       COUNT(*) AS expected_terminals
FROM pos_terminals pt
WHERE (pt.source IS NULL OR pt.source <> 'field_discovery')
  AND (@client_id IS NULL OR pt.client_id = @client_id)
  AND (@region    IS NULL OR pt.region    = @region)
GROUP BY pt.region WITH ROLLUP
ORDER BY expected_terminals DESC;
```

```sql
-- 3. Terminals by model (for example: one client's terminals per model)
SELECT COALESCE(pt.terminal_model, '(not recorded)') AS model,
       COUNT(*) AS terminals
FROM pos_terminals pt
WHERE (pt.source IS NULL OR pt.source <> 'field_discovery')
  AND (@client_id IS NULL OR pt.client_id = @client_id)
  AND (@region    IS NULL OR pt.region    = @region)
GROUP BY pt.terminal_model
ORDER BY terminals DESC;
```

```sql
-- 4. Discovered terminals (found on site), and whether each has been visited
SELECT pt.terminal_id, pt.merchant_name, pt.city, pt.terminal_model, pt.created_at,
       EXISTS (SELECT 1 FROM technician_visits tv WHERE tv.pos_terminal_id = pt.id) AS visited
FROM pos_terminals pt
WHERE pt.source = 'field_discovery'
  AND (@client_id IS NULL OR pt.client_id = @client_id)
ORDER BY pt.created_at DESC
LIMIT 1000;
```

```sql
-- 5. Coverage summary: expected, discovered, visited, coverage %
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT t.*,
       t.expected - t.visited_original_list AS not_yet_visited,
       ROUND(t.visited_original_list / NULLIF(t.expected, 0) * 100, 1) AS coverage_pct
FROM (
  SELECT
    (SELECT COUNT(*) FROM pos_terminals pt
       WHERE (pt.source IS NULL OR pt.source <> 'field_discovery')
         AND (@client_id IS NULL OR pt.client_id = @client_id)
         AND (@region    IS NULL OR pt.region    = @region))                    AS expected,
    (SELECT COUNT(*) FROM pos_terminals pt
       WHERE pt.source = 'field_discovery'
         AND (@client_id IS NULL OR pt.client_id = @client_id))                 AS discovered,
    (SELECT COUNT(*) FROM latest l JOIN pos_terminals pt ON pt.id = l.pos_terminal_id
       WHERE pt.source IS NULL OR pt.source <> 'field_discovery')               AS visited_original_list,
    (SELECT COUNT(*) FROM latest l JOIN pos_terminals pt ON pt.id = l.pos_terminal_id
       WHERE pt.source = 'field_discovery')                                     AS visited_discovered,
    (SELECT COUNT(*) FROM latest)                                               AS visited_in_total
) t;
```

```sql
-- 6. Coverage by region: expected, visited, percentage
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT COALESCE(pt.region, '(no region)') AS region,
       COUNT(*)                           AS expected,
       COUNT(l.pos_terminal_id)           AS visited,
       ROUND(COUNT(l.pos_terminal_id) / COUNT(*) * 100, 1) AS coverage_pct
FROM pos_terminals pt
LEFT JOIN latest l ON l.pos_terminal_id = pt.id
WHERE (pt.source IS NULL OR pt.source <> 'field_discovery')
  AND (@client_id IS NULL OR pt.client_id = @client_id)
  AND (@region    IS NULL OR pt.region    = @region)
GROUP BY pt.region
ORDER BY expected DESC;
```

---

## 7. What the visits found (each terminal counted once, on its latest visit)

```sql
-- 7. Device outcome: Working / Not Working / Not Found / Denied Access
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT s.status,
       COUNT(*) AS terminals,
       ROUND(COUNT(*) * 100 / SUM(COUNT(*)) OVER (), 1) AS pct_of_visited
FROM (
  SELECT CASE LOWER(l.terminal_status)
           WHEN 'working'       THEN 'Working'
           WHEN 'not working'   THEN 'Not Working'
           WHEN 'not found'     THEN 'Not Found'
           WHEN 'denied access' THEN 'Denied Access'
         END AS status
  FROM latest l
  WHERE LOWER(l.terminal_status) IN ('working', 'not working', 'not found', 'denied access')
) s
GROUP BY s.status
ORDER BY terminals DESC;
```

```sql
-- 8. Active / Inactive / Not Found / Denied Access
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT CASE l.terminal_status_during_visit
         WHEN 'active'        THEN 'Active'
         WHEN 'inactive'      THEN 'Inactive'
         WHEN 'not_found'     THEN 'Not Found'
         WHEN 'access_denied' THEN 'Denied Access'
         WHEN 'relocated'     THEN 'Relocated'
         WHEN 'replaced'      THEN 'Replaced'
       END AS status,
       COUNT(*) AS terminals,
       ROUND(COUNT(*) * 100 / SUM(COUNT(*)) OVER (), 1) AS pct_of_visited
FROM latest l
WHERE l.terminal_status_during_visit IS NOT NULL
GROUP BY l.terminal_status_during_visit
ORDER BY terminals DESC;
```

```sql
-- 9. Issues found: one count per issue (the list is split; includes "No issues")
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT TRIM(jt.issue) AS issue, COUNT(*) AS terminals
FROM latest l
CROSS JOIN JSON_TABLE(
       CONCAT('["', REPLACE(JSON_UNQUOTE(l.issues_found), ',', '","'), '"]'),
       '$[*]' COLUMNS (issue VARCHAR(120) PATH '$')
     ) jt
WHERE l.issues_found IS NOT NULL
  AND TRIM(jt.issue) <> ''
GROUP BY TRIM(jt.issue)
ORDER BY terminals DESC;
```

```sql
-- 10. Corrective actions: one count per action, plus "Not recorded"
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT a.action, COUNT(*) AS terminals
FROM (
  SELECT TRIM(jt.action) AS action
  FROM latest l
  CROSS JOIN JSON_TABLE(
         CONCAT('["', REPLACE(l.corrective_action, ',', '","'), '"]'),
         '$[*]' COLUMNS (action VARCHAR(120) PATH '$')
       ) jt
  WHERE l.corrective_action IS NOT NULL AND TRIM(l.corrective_action) <> ''
  UNION ALL
  SELECT 'Not recorded'
  FROM latest l
  WHERE l.corrective_action IS NULL OR TRIM(l.corrective_action) = ''
) a
WHERE a.action <> ''
GROUP BY a.action
ORDER BY terminals DESC;
```

```sql
-- 11. Issues addressed: of the terminals with an issue, how many were dealt with
--     Addressed = Resolved / Collected / Replaced, with nothing still outstanding.
--     Outstanding = Follow-up needed / Replacement needed / To collect device.
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT s.status,
       COUNT(*) AS terminals,
       ROUND(COUNT(*) * 100 / SUM(COUNT(*)) OVER (), 1) AS pct_of_issues_raised
FROM (
  SELECT CASE
           WHEN l.corrective_action IS NULL OR TRIM(l.corrective_action) = ''             THEN 'Not recorded'
           WHEN l.corrective_action REGEXP 'Follow-up needed|Replacement needed|To collect device' THEN 'Outstanding'
           WHEN l.corrective_action REGEXP 'Resolved|Collected|Replaced'                  THEN 'Addressed'
           WHEN l.corrective_action = 'No action needed'                                  THEN 'No action required'
           ELSE 'Other'
         END AS status
  FROM latest l
  WHERE l.issues_found IS NOT NULL
    AND JSON_UNQUOTE(l.issues_found) NOT IN ('', 'No issues')
) s
GROUP BY s.status
ORDER BY terminals DESC;
```

---

## 8. Lists to work from

```sql
-- 12. Visited terminals with what was found (latest visit)
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT pt.terminal_id, pt.merchant_name, pt.region, pt.city, l.visit_date,
       l.terminal_status, l.terminal_status_during_visit AS state,
       JSON_UNQUOTE(l.issues_found) AS issues, l.corrective_action
FROM latest l
JOIN pos_terminals pt ON pt.id = l.pos_terminal_id
ORDER BY l.visit_date DESC
LIMIT 1000;
```

```sql
-- 13. Not yet visited (original list) within the chosen dates
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT pt.terminal_id, pt.merchant_name, pt.region, pt.city, pt.physical_address
FROM pos_terminals pt
LEFT JOIN latest l ON l.pos_terminal_id = pt.id
WHERE l.pos_terminal_id IS NULL
  AND (pt.source IS NULL OR pt.source <> 'field_discovery')
  AND (@client_id IS NULL OR pt.client_id = @client_id)
  AND (@region    IS NULL OR pt.region    = @region)
ORDER BY pt.region, pt.merchant_name
LIMIT 1000;
```

```sql
-- 14. Terminals visited more than once
SELECT pt.terminal_id, pt.merchant_name, COUNT(*) AS visits,
       MIN(tv.visit_date) AS first_visit, MAX(tv.visit_date) AS last_visit
FROM technician_visits tv
JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
WHERE (@client_id IS NULL OR pt.client_id = @client_id)
  AND (@region    IS NULL OR pt.region    = @region)
  AND (@from_date IS NULL OR tv.visit_date >= @from_date)
  AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
GROUP BY pt.id, pt.terminal_id, pt.merchant_name
HAVING COUNT(*) > 1
ORDER BY visits DESC
LIMIT 500;
```

```sql
-- 15. Visits per technician
SELECT CONCAT(e.first_name, ' ', e.last_name) AS technician,
       COUNT(*)                          AS visits,
       COUNT(DISTINCT tv.pos_terminal_id) AS terminals
FROM technician_visits tv
JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
LEFT JOIN employees e ON e.id = tv.technician_id
WHERE (@client_id IS NULL OR pt.client_id = @client_id)
  AND (@region    IS NULL OR pt.region    = @region)
  AND (@from_date IS NULL OR tv.visit_date >= @from_date)
  AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
GROUP BY tv.technician_id, e.first_name, e.last_name
ORDER BY visits DESC;
```

```sql
-- 16. Visits per day
SELECT DATE(tv.visit_date) AS day, COUNT(*) AS visits, COUNT(DISTINCT tv.pos_terminal_id) AS terminals
FROM technician_visits tv
JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
WHERE (@client_id IS NULL OR pt.client_id = @client_id)
  AND (@region    IS NULL OR pt.region    = @region)
  AND (@from_date IS NULL OR tv.visit_date >= @from_date)
  AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
GROUP BY DATE(tv.visit_date)
ORDER BY day;
```

```sql
-- 17. Map points: where each terminal was seen on its latest visit
WITH latest AS (
  SELECT x.* FROM (
    SELECT tv.*, ROW_NUMBER() OVER (PARTITION BY tv.pos_terminal_id ORDER BY tv.visit_date DESC, tv.id DESC) AS rn
    FROM technician_visits tv
    JOIN pos_terminals pt ON pt.id = tv.pos_terminal_id
    WHERE (@client_id IS NULL OR pt.client_id = @client_id)
      AND (@region    IS NULL OR pt.region    = @region)
      AND (@from_date IS NULL OR tv.visit_date >= @from_date)
      AND (@to_date   IS NULL OR tv.visit_date <  DATE_ADD(@to_date, INTERVAL 1 DAY))
  ) x WHERE x.rn = 1
)
SELECT pt.terminal_id, pt.merchant_name, l.terminal_status_during_visit AS state,
       l.latitude, l.longitude
FROM latest l
JOIN pos_terminals pt ON pt.id = l.pos_terminal_id
WHERE l.latitude IS NOT NULL AND l.longitude IS NOT NULL
LIMIT 5000;
```

---

## 9. Other areas (these tables may be empty at present)

```sql
-- 18. Tickets by status and priority
SELECT t.status, t.priority, COUNT(*) AS tickets
FROM tickets t
WHERE (@client_id IS NULL OR t.client_id = @client_id)
  AND (@from_date IS NULL OR t.created_at >= @from_date)
  AND (@to_date   IS NULL OR t.created_at <  DATE_ADD(@to_date, INTERVAL 1 DAY))
GROUP BY t.status, t.priority
ORDER BY tickets DESC;
```

```sql
-- 19. Job assignments by status and technician
SELECT CONCAT(e.first_name, ' ', e.last_name) AS technician, ja.status, COUNT(*) AS jobs
FROM job_assignments ja
LEFT JOIN employees e ON e.id = ja.technician_id
WHERE (@client_id IS NULL OR ja.client_id = @client_id)
  AND (@from_date IS NULL OR ja.scheduled_date >= @from_date)
  AND (@to_date   IS NULL OR ja.scheduled_date <= @to_date)
GROUP BY ja.technician_id, e.first_name, e.last_name, ja.status
ORDER BY jobs DESC;
```

```sql
-- 20. Projects by status
SELECT p.status, COUNT(*) AS projects, SUM(p.estimated_terminals_count) AS estimated_terminals
FROM projects p
WHERE (@client_id IS NULL OR p.client_id = @client_id)
GROUP BY p.status
ORDER BY projects DESC;
```

```sql
-- 21. Refresh the column list (use this to keep section 4 up to date)
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('pos_terminals', 'technician_visits', 'visits', 'visit_terminals',
                     'clients', 'tickets', 'job_assignments', 'projects',
                     'terminal_transaction_stats', 'terminal_site_assignments')
ORDER BY TABLE_NAME, ORDINAL_POSITION;
```

---

## 10. Asking an AI for a new query

Copy this, fill in the last line, and paste section 3 and the schema in section 4 beneath it:

```text
You are helping me write read-only MySQL 8.0 queries for a field-service database.
Rules:
- Use only SELECT, or WITH ... SELECT. Never INSERT, UPDATE, DELETE, DROP or ALTER.
- Count each terminal once, on its latest visit, unless I say otherwise
  (use ROW_NUMBER() OVER (PARTITION BY pos_terminal_id ORDER BY visit_date DESC, id DESC)).
- Original-list terminals are pos_terminals.source <> 'field_discovery' (or NULL).
- issues_found is a JSON string holding a comma-separated list: use JSON_UNQUOTE(), and split lists
  with JSON_TABLE when I want one count per item. corrective_action is a comma-separated list too.
- Filter visits by technician_visits.visit_date (local time). Add LIMIT to list queries.
- Name the columns clearly, and tell me in one sentence what each filter does.

My question: <describe the report in plain words, for example "terminals per model for client 1">
```

Before you trust a new query:

1. Run it on a small filter first (one region, one week).
2. Check the totals against a figure you know. For example, expected coverage for the whole estate should be the size of the original list.
3. If a count looks too high, check whether you are counting visits rather than terminals.
4. If a list query is slow or huge, add a tighter `LIMIT` or a date filter.
