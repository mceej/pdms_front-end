# DSWD Payout Dashboard (DATS)

A Vue 3 front end for tracking DSWD payouts. People sign in with a Firebase account, and the page they get depends on their role: Admin, MANCOM, RDV Focal (CIS) or RDV Focal (DRMD).

Logins, users, targets, payout figures and the audit log all live in Firebase.

## Tech stack

| Layer | Technology | Version |
|---|---|---|
| Front end | [Vue 3](https://vuejs.org) single-file components (`<script setup>`) | 3.5 |
| UI components | [PrimeVue](https://primevue.org) (Aura theme) with PrimeIcons | 4.x |
| Charts | [Chart.js](https://www.chartjs.org), through PrimeVue's `Chart` component | 4.x |
| Styling | Scoped CSS in each component, plus [Tailwind CSS](https://tailwindcss.com) | 4.x |
| Build tool | [Vite](https://vite.dev) | 8.x |
| Logins and data | [Firebase](https://firebase.google.com) Authentication + Realtime Database | 12.x |
| Server-side | Plain PHP — the entry page and account management | 8.4 |
| Dev environment | Docker Compose | |

**How the pieces connect:**

1. The `php` container serves `public/index.php` on port 8000: an empty `<div id="app">` plus the tags that load the Vue app.
2. In development the page loads the Vue code from Vite on port 5173, so saving a file updates the browser. Without `VITE_DEV_SERVER`, it loads the built files from `public/build`.
3. `resources/FrontEnd/app.js` registers the PrimeVue components and mounts `App.vue`.
4. Signing in goes through Firebase Authentication. The person's role comes from `users/{uid}` in the database, and `App.vue` shows the page for that role.
5. Creating accounts, setting passwords and blocking sign-in happen in `public/api/admin-users.php`, because a browser is not allowed to manage other people's logins. The same endpoint answers with the user list, so the staff list need not be readable from a browser at all.
6. The dashboard figures, the audit log and the audit export are worked out by the server too, in `public/api/metrics.php`, `public/api/audit.php` and `public/api/audit-export.php`. Each checks the caller's ID token first, and the last two also check the caller is an administrator.
6. Every table reads the database through `resources/FrontEnd/data/`, so pages never touch Firebase directly.

## Requirements

- **[Docker Desktop](https://www.docker.com/products/docker-desktop/)**
- Access to the **`pdmsfoxi`** Firebase project

To run it without Docker you need **PHP 8.3+** and **Node.js 20.19+ or 22.12+**.

## First-time setup

```sh
git clone https://github.com/mceej/pdms_front-end.git
cd pdms_front-end
cp .env.example .env
```

Two files are needed, and **neither belongs in git**:

| File | Where it comes from | What it is for |
|---|---|---|
| `.env` | Firebase console → Project settings → General → Your apps | Lets the browser reach Firebase. Not secret. |
| `service-account.json` | Firebase console → Project settings → Service accounts → Generate new private key | Lets the server manage accounts. **Secret.** |

Then start it:

```sh
docker compose up
```

Open **http://localhost:8000**. The first start takes a few minutes while it installs npm packages inside the container. `Ctrl+C` stops it, or `docker compose down` from another terminal.

| Address | What it is |
|---|---|
| http://localhost:8000 | The app. Always use this one. |
| http://localhost:5173 | Vite's file server, which only feeds the page above. |

## Signing in

There is no self-registration and no password reset. An administrator creates every account on the **User Management** page, choosing the person's name, email, section, role and first password.

Roles decide the page:

| Role | Section | Page |
|---|---|---|
| ADMIN | any | Admin (dashboard, audit log, user management) |
| MANCOM | any | MANCOM |
| RDV Focal | CIS | RDV CIS |
| RDV Focal | DRMD | RDV DBRM |

An account marked **Inactive** cannot sign in at all — the status also disables the Firebase login.

## Firebase

| Piece | Where |
|---|---|
| Project | `pdmsfoxi` ([console](https://console.firebase.google.com/project/pdmsfoxi/overview)) |
| Logins | Authentication, email and password |
| Data | Realtime Database (`asia-southeast1`) |
| Security rules | [`database.rules.json`](database.rules.json) in this repository |

The rules deny everything by default. A person reads their own profile and nobody else's; an administrator changes profiles, but reads the staff list through the server. Payout targets, payout records and the audit log are closed to the browser entirely — all three are reached through the endpoints above, which check the caller first.

Those endpoints sign their own requests with the service-account key, which ignores the rules. The rules are the second lock, not the only one: every endpoint checks the caller's ID token and their role before it reads or writes anything.

After editing the rules, publish them:

```sh
npx firebase-tools login
npx firebase-tools deploy --only database
```

The database branches are `users`, `targets`, `targetHistory`, `geographies`, `payoutRecords`, `summaries` and `auditLogs`. Each holds flat records keyed by id, so the data can move to Firestore later without reshaping it.

## Payout targets

Targets are read and saved through `public/api/targets.php`; the checks live in `src/TargetRules.php`.

- An administrator or MANCOM reads every section, an RDV Focal their own. An administrator or the section's RDV Focal writes; MANCOM only reads.
- Target beneficiaries are a whole number of 1 or more, End Date is not before Start Date, and the province, city/municipality and barangay must be places in `geographies`, each inside the one above.
- A target duplicates another when the section, program type, type of assistance and barangay match and the dates overlap. The same site on different days is allowed.
- A saved target keeps its program type. Every add and edit is stored in `targetHistory/<target id>` with who, when and what changed, and in the audit log.

Run `php scripts/check-target-rules.php` after changing a rule. `geographies` must hold the real PSGC places the forms offer; `php scripts/add-psgc-province.php` adds a province's towns and barangays.

## Sign-in and sign-out log

Every completed sign-in starts a session kept by the server, at `sessions/<account id>`, and is recorded in the audit log under the module **Authentication**:

| Action | Activity | When |
|---|---|---|
| Log In | Logged in with password and OTP (or remembered device, or OTP-exempt account) | the sign-in completes in `public/api/login-otp.php` |
| Log Out | Signed Out | the Logout button, through `public/api/session.php` |
| Log Out | Session Time Out | the session is past its time; dated when it expired, even if the tab was closed |
| Log Out | Session Terminated: signed in from another device | the same account signs in anywhere else |

Each entry carries the time, account, role, IP address of the session's device and the session id. The browser cannot write audit entries at all. A session lasts `SESSION_HOURS` (8 by default); set `SESSION_HOURS=0.03` on the `php` service in `docker-compose.yml` to try a two-minute session. Run `php scripts/check-session-log.php` after changing `src/SessionLog.php`.

## Sample data

The dashboard reads Firebase. A new database starts empty, so fill it with the sample set — 26 Region XI locations, 45 payout records and 10 targets per section:

```sh
php scripts/seed-firebase.php     # add --force to overwrite branches that already hold data
```

It never touches `users`, so logins and profiles are safe. The figures it loads come from `resources/FrontEnd/mock/payoutData.json`.

## Importing a served list

An RDV Focal or an admin imports a CSV on the **Import Served List** page. The file goes to
`public/api/served-lists.php`, which checks it, writes the payout records and records the import in the audit
log — successes and failures alike.

The shape is the one in [`Serve List - Template.csv`](Serve%20List%20-%20Template.csv): one beneficiary per
row, with all thirteen columns present. Order and capitalisation do not matter; a missing column does, and the
file is refused whole with the missing names listed.

| Column | Example | What it becomes |
|---|---|---|
| `CONTROL NUMBER` | DDO-FOXI-00001 | the beneficiary's reference |
| `BIRTH DAY` / `BIRTH MONTH` / `BIRTH YEAR` | 1 / 1 / 1999 | one date of birth |
| `SEX` | MALE | Male or Female |
| `BARANGAY` / `PROVINCE` / `CITY/MUNICIPALITY` | CONSOLACION / DAVAO DE ORO / MAWAB | where the row happened |
| `AMOUNT` | 5000 | what was disbursed |
| `DATE LAST SERVED` | 13/03/2026 | the date served — **day first** |
| `PAYOUT SITE` | SALVACION | the site, or the barangay when blank |
| `TYPE OF ASSISTANCE` | FOOD ASSISTANCE | what the dashboard's assistance filter reads |
| `CHARGING` | AICS | the programme type: AICS, AKAP or AICS-Uplift, or ECT |

Three things follow from the template that are worth knowing:

- **The row says where it happened, not the form.** The form's province, city and barangay are what the import
  is filed under and the fallback for a row that names nowhere, but a row naming a place of its own is believed
  — so one file may cover several barangays. A row naming a place that is not in `geographies` is skipped and
  said so, never quietly re-filed under the form's choice.
- **There is no paid column.** A served list is the record of money handed over, so a row counts as paid when
  its `AMOUNT` is above zero.
- **`CHARGING` must belong to the import's programme.** An AICS import takes AICS, AKAP and AICS-Uplift rows; a
  row charged to ECT is skipped rather than quietly filed under the wrong programme.

[`scripts/sample-served-list.csv`](scripts/sample-served-list.csv) is a working example that spans two
barangays. Rows that fail a check are skipped and counted, and the reason is kept in the audit entry; the rest
still import. When every row fails, the refusal names the first few reasons rather than only saying none were
usable.


### Every payout record belongs to an import

Each import creates a record in the `servedLists` branch, and every payout row it brings in carries that
import's id. The sample data is no different: seeding creates an import called "Region XI sample data" holding
its 45 rows.

Deleting an import on the Import Served List page therefore removes its payout records as well, and the dashboard
figures change accordingly. The page asks first, naming the file and how many records will go. An RDV Focal may
delete the imports they made; an administrator may delete any. Both are recorded in the audit log.

The programme follows the person's section — CIS imports AICS, DRMD imports ECT — and an ECT import must name
the disaster. Importing the same file into the same barangay twice is refused; send it again with `replace` to
overwrite the earlier rows.

### Programmes and the types within them

Money is paid under two programmes: **AICS** and **ECT**. That is what a payout record carries, and it is what
the dashboard's two tabs are.

**AKAP** and **AICS-Uplift** are run under AICS, so a record belonging to one carries both — `AICS` as its
programme, the type alongside it — and the dashboard reaches them through `program_type` rather than `program`.
A CIS import asks which of the three it is, because nothing in a served list says. An ECT import has no choice
to make.

Records imported before the type was recorded have none, and count as the plain programme. Filtering to AKAP or
Uplift therefore leaves them out, and the dashboard says how many rather than letting a zero speak for itself.

## Useful commands

| Command | What it does |
|---|---|
| `docker compose up` | Starts the app (PHP on 8000, Vite on 5173) |
| `docker compose down` | Stops it |
| `docker compose logs -f vite` | Shows the front-end build output |
| `npm run build` | Builds the front end into `public/build` |
| `npx firebase-tools deploy --only database` | Publishes the security rules |
| `php scripts/seed-firebase.php` | Fills the database with sample data |

## Project structure

```
docker-compose.yml                  PHP + Vite containers
vite.config.js                      Build and dev-server settings
database.rules.json                 Firebase security rules
config.php                          Server settings (not web-accessible)
service-account.json                Firebase admin key — secret, never committed
src/                                PHP classes (FirebaseAdmin, GoogleServiceAccount, HttpJson)
public/index.php                    The page that loads the Vue app
src/AuditLog.php                    Reads and filters the audit log
public/api/admin-users.php          The user list; create accounts, set passwords, block sign-in
public/api/audit.php                Reads the audit log, and records entries with the caller’s address
public/api/audit-export.php         The audit log as a CSV file, for a chosen date range
public/api/metrics.php              The dashboard figures
public/api/served-lists.php         Imports a served-list CSV, and deletes an import
scripts/seed-firebase.php           Loads the sample data
resources/FrontEnd/app.js           Vue entry point; registers PrimeVue
resources/FrontEnd/firebase/        Firebase connection
resources/FrontEnd/auth/            Sign in, sign out, role lookup
resources/FrontEnd/data/            Database reads and server calls, one file per table
resources/FrontEnd/App.vue          Root component (login or the role's page)
resources/FrontEnd/LoginPage.vue    Login page layout
resources/FrontEnd/pages/           One folder per role
resources/FrontEnd/dashboard/       Dashboard parts (table, charts, overview)
resources/FrontEnd/components/      Shared components (sidebar, login form, dialogs)
resources/FrontEnd/mock/            The sample figures the seed script reads
logo/                               DSWD logos, loaded through Vite
memory.md                           Team coding rules (code ethics)
```

## Troubleshooting

- **"Firebase is not set up yet":** `.env` is missing or empty. Copy `.env.example` and fill it in, then `docker compose restart vite`.
- **"Only an active administrator can do this":** the signed-in account isn't an active Admin in `users`.
- **"Permission denied" in the browser console:** the security rules haven't been published, or the account is reading something its role can't.
- **Account management fails with a key error:** `service-account.json` is missing from the project root.
- **The page says to run `npm run build`:** either start Vite (`docker compose up`) or build the front end.
- **Port 8000 or 5173 is already in use:** stop whatever is using it, or change the port mapping in `docker-compose.yml`.
- **npm packages look broken after switching branches:** `docker compose down -v`, then `docker compose up`.
