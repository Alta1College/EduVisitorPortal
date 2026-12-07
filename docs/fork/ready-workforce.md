<!--
SPDX-FileCopyrightText: 2026 Simon Grant
SPDX-License-Identifier: GPL-3.0-or-later
-->

# Staff from Ready Workforce

Setup guide for the `ready_workforce` staff driver. Part of
[sis-workforce-roll-call.md](sis-workforce-roll-call.md).

The portal reads Ready Workforce's REST API (OpenAPI document 1.26) to know who works at each
site today:

- **Staff list** (nightly): every active employee, including relief staff. Name, plus mobile
  number for emergency SMS.
- **Today** (every 15 minutes during school hours):
  - roster shifts at each site;
  - approved leave, which removes a shift only when it covers the whole shift;
  - clockings of people without a roster shift (relief staff).

It only reads. Data the API returns that the portal does not use is dropped before anything is
stored. For example, the personal-details endpoint also returns date of birth, home address and
next of kin, and only the mobile number and preferred name are kept. The portal never calls
payroll, payslip or bank endpoints.

## 1. Ask ReadyTech for API access

Request an OAuth2 **client credentials** client for the production API
(`https://restapi.zambion.com`) and, for testing, the UAT API
(`https://restapi.uat.zambion.com`), with these **read** scopes:

| Scope | Used for |
|---|---|
| `Employee:Read` | Staff list, mobile numbers, leave applications |
| `Roster:Read` | Today's roster shifts |
| `Clocking:Read` | Relief staff clock-ins |
| `Organisation:Read` | Optional: only for the location list command below |

`Employee:Read` also allows payroll and payslip endpoints. Ask ReadyTech whether a client can be
limited further. Either way, the portal never calls them, and the client secret is a secret like
any other.

## 2. Configure the portal

```env
PEOPLE_SOURCES_ENABLED=true
PEOPLE_STAFF_DRIVER=ready_workforce
READY_WORKFORCE_URL=https://restapi.zambion.com
READY_WORKFORCE_CLIENT_ID=<client id>
READY_WORKFORCE_CLIENT_SECRET=<client secret>
READY_WORKFORCE_SCOPES="Employee:Read Roster:Read Clocking:Read"
READY_WORKFORCE_TIMEZONE=          # empty: APP_TIMEZONE (Ready Workforce times have no offset)
READY_WORKFORCE_MOBILE_NUMBERS=false   # true reads each employee's mobile number (see below)
```

Staff mobile numbers are only read when `READY_WORKFORCE_MOBILE_NUMBERS=true`. Leave it off until
staff emergency SMS is built: nothing uses the numbers yet, so collecting them has no purpose.

The URL must be `https://`. The access token is requested once per sync and kept only in memory.

## 3. Map locations to sites

Each site's **Location IDs in the workforce system** setting lists the Ready Workforce
location IDs (UUIDs) whose staff appear in that site's roll calls. To see them (needs
`Organisation:Read`):

```sh
php artisan visitorportal:people:workforce-locations
```

## 4. Check

```sh
php artisan visitorportal:people:sync staff
php artisan visitorportal:people:sync staff_today
```

The output shows counts only, for example
`staff_today: ok (received 64, stored 41, relief 3, unknown_staff 0, unmapped 23, other_days 0, skipped 0)`.
`unmapped` counts shifts and clock-ins at locations no site maps.

## How "today" is worked out

- **Roster shifts** starting today, at mapped locations.
- **Leave** with status `Approved` or `CancellationDeclined` that covers the **whole** shift
  removes it. Pending, cancelled or partial leave keeps the person on the list: in an emergency
  it is better to look for someone who turns out to be away than to miss someone.
- **Relief staff:** employees with clockings today and no roster shift. Clockings are taken to
  alternate in and out: an odd number means still on site (no end time), an even number means
  clocked out at the last clocking. *This needs confirming against real clockings from the UAT
  server.*
- Permanent staff's clockings are ignored; their roster decides.

## Error codes

| Code | Meaning |
|---|---|
| `RW_NOT_CONFIGURED` | Client ID or secret missing, or the URL is not `https://`. |
| `RW_AUTH_FAILED` | The token request was refused (wrong client ID or secret). |
| `RW_SCOPE` | The client lacks a scope an endpoint needs. |
| `RW_RATE_LIMITED` | Still rate-limited after retries (the portal waits as `RateLimit-Reset` says). |
| `RW_UNAVAILABLE` | Ready Workforce returned server errors after retries. |
| `RW_UNREACHABLE` | Network or DNS failure, or a timeout. |
| `RW_BAD_RESPONSE` | A response was not the expected JSON list. |
| `RW_TOO_MANY_PAGES` | More than 200 pages; raise `READY_WORKFORCE_PAGE_SIZE`. |
| `RW_REQUEST_<status>` | Any other HTTP error. |
| `SUSPICIOUS_DROP` | The staff list shrank by more than half; nothing was changed. |

A failed sync changes nothing; roll calls keep using the last successful sync.
