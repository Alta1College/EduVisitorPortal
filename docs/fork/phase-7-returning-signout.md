# Phase 7: Returning visitors and self sign-out

Status: **for review**. Branch `feature/phase-7-returning-signout`.

The brief's Phase 7 (§15, §17): privacy-safe recognition of returning visitors, and secure
self sign-out at the kiosk and by emailed link. Settings → Visitor experience gains
**Recognise returning visitors** and **Email a sign-out link** (both default Yes, per site).

## Self sign-out

| Where | How | Recorded as |
|---|---|---|
| Kiosk | **End visit** (top right; label from the "Sign-out label" setting) → name → confirm → "Goodbye, Pat!" (clears after 10 s) | `kiosk` |
| Phone | Scanning the QR code again on the phone that signed in shows "You're signed in, Pat — End visit" | `qr` |
| Email | Visitors who gave an email get a one-time link; opening it shows a button, pressing it signs out | `email_link` |

- **Unattended kiosk** (default): exact first **and** last name, case-insensitive. No partial
  matches, no list of who is on site. Several matches (same name) are told apart by sign-in time.
- **Staffed kiosk** (Kiosk → "Staffed by reception"): names are suggested from two letters, as
  reception can see who is on site anyway.
- Matches are shown as "Pat P." with the sign-in time, carried as encrypted, site-bound option
  tokens valid for 10 minutes; the attendance is re-checked when the visitor confirms.
- Phones never offer name lookup (internet-reachable); they rely on their own HttpOnly cookie
  holding the departure token (36 h, cleared on sign-out).
- Emailed link: `/leave/{token}`, the Phase 4 departure token (~238 bits, hashed at rest, single
  use, 36 h, invalid once the visitor is signed out by any route). `GET` only shows the button
  (mail scanners fetch links); `POST` signs out. The mail is sent after the response, not queued,
  so the plain token is never written to the jobs table; a mail failure is audited and never
  undoes the sign-in.

## Returning visitors

Every sign-in (kiosk or phone) keeps the visitor record and the answers to questions marked
**Remember for returning visitors** (Form fields → per question; e.g. WWCC number and photo on,
reason for visit off). Signatures, checkboxes and acknowledgements are always given afresh.

- After choosing a visitor type, the visitor starts with **email or mobile number** (skipped
  when the type hides both). Only a valid email address or a phone number (8+ digits) is
  accepted; anything else, such as a name, is refused with a message. An exact match offers the
  saved record; mobile numbers compare by their last nine digits (indexed column
  `visitors.phone_tail`), so `0412 345 678` and `+61 412 345 678` match. No match: the value is
  carried into the details form. 10 lookups/min per kiosk or per phone address.
- The visitor confirms with **That's me** (or **That's not me**, which clears everything).
- **Kiosk and phone alike** (since November 2026): only a masked summary ("Casey C. ·
  c•••@s•••.example · •••• 678 · Company saved"), no photo. Saved fields show their masked value
  and cannot be edited; the server merges saved values in at submit (`ReturningVisitors::merge`
  and `mergeAnswers`, used by the screen and by `RegisterArrival`). Knowing someone's email
  address or mobile number never reveals their details or photo, and cannot change their record.
- **Changing saved details needs an emailed code.** "Change my details" sends a six-digit code
  to the saved email address (`ReturningVisitorCodes`: valid 10 minutes, stored hashed, bound to
  that screen, 5 wrong tries void it, at most 3 codes per person per 15 minutes; audited
  `returning_visitor.code_sent` / `code_failed` / `verified`). After the right code, the saved
  details, remembered answers and photo are shown and editable (the token becomes "verified").
  Without a saved email address, reception changes the details. Until verified, typed values
  never replace saved details or saved text answers (e.g. a card number); a **new photo** may
  always be taken, so the badge shows the person who is actually there.
- **Until verified, "That's me" only signs in under the record** (review 2026-12, H1). An email
  address or mobile number typed into an empty field is used for that sign-in (validation and
  the sign-out link) but never saved to the record, so it cannot redirect the next code. Saved
  credential answers and saved photos or files are not reused: the visitor types the credential
  number and takes a new photo. Only an empty field that does not identify the record, such as
  the company, may be filled in.
- The saved photo (after verification, kiosk only) is served by `/kiosk/returning-photo` to
  enrolled kiosks of the same site only, with a 30-minute encrypted token, `no-store`.
- A reused photo or file is copied into the new visit, so each visit keeps its own evidence and
  the evidence retention purge still works per visit; once purged, it is no longer offered.
- **Nothing is remembered on the device.** Records are always found in the database by email or
  mobile number, on the kiosk and on phones alike. The only cookie a phone gets is the sign-out
  cookie of a visit that is still open (below). "That's not me" returns to the lookup.
- `RegisterArrival` reuses the confirmed visitor record (refreshing details only when verified)
  instead of creating a duplicate. Once verified, it also signs them out of an earlier visit at
  the same site they forgot to end, so roll call lists them once (audited
  `public.arrival.closed_previous`). An unverified sign-in leaves earlier visits open: listed
  twice is the safe side in an evacuation.

## Threat model updates (Phase 4 items 4 and 5)

| # | Threat | Control |
|---|---|---|
| 4 | Visitor data leak via matching | Exact email or mobile only, 10 lookups/min per kiosk or phone address, confirmation required; every screen gets a masked summary with values merged server-side; seeing or changing saved values needs a code emailed to the saved address; per-question opt-in to remember answers; nothing stored on devices |
| 5 | Sign-out abuse | Unattended kiosk: exact full name + confirm, 10 lookups/min; staffed: suggestions 30/min; option tokens encrypted, site-bound, 10 min; email link POST-only, single use, 36 h; phone cookie HttpOnly |
| new | Signing someone else out at an unattended kiosk | Requires their exact full name; audited with channel; reception still sees the attendance history |

## Not in this phase

- One-time codes by email/SMS to prove ownership of an address (would need SMS delivery).
- A database constraint for "one active attendance per visitor" — the arrival command closes
  forgotten ones; add the constraint with the generated column in a later hardening pass.

## Tests

`SelfSignOutTest` (6) and `ReturningVisitorTest` (8): exact-name kiosk sign-out with tokens
invalidated, staffed suggestions and duplicates without ids, other-site and stale options
refused, phone cookie sign-out (channel `qr`) and no name lookup on phones, emailed link
(GET does not sign out, POST does, second use and unknown tokens refused), setting and
no-address cases; kiosk lookup by mobile in another format loads details, remembered answer
and photo (reason asked again, photo copied into the new visit); partial values reveal nothing
and carry into the form; record reused and updated, forgotten sign-in closed; decline and
setting off; phone lookup keeps every saved value out of component state and still signs in;
phone keeps only the sign-out cookie and looks up the database on every visit; photo route refuses non-kiosks, other sites and bad
tokens; masks.
