# Restaurant Management System (RMS)
## Developer onboarding and project documentation

This document helps a new developer install, run, and navigate the RMS codebase. The repository contains a Vue 3/Vite frontend and a Laravel 12 API. Local configuration and credentials belong in ignored `.env` files and must never be committed.

## 1. What the application does

RMS is a multi-tenant restaurant operations and management platform. Restaurant users work with orders, POS, kitchen tickets, tables, reservations, customers, menu, stock, suppliers, staff, attendance, schedules, salary, expenses, accounting, reports, settings, and audit history. A separate Super Admin area manages restaurants, subscriptions, and platform payments.

The frontend is a single page application. It calls the Laravel JSON API under `/api`. Tenant entry/resolution is handled through a restaurant tenant key/domain; tenant data is isolated according to the configured tenancy mode. Central platform records use the `central` database connection.

## 2. Technology stack

- Frontend: Node.js 22.18+ (or 24.12+), npm, Vue 3, Vite 8, Vue Router, Pinia, Axios, Bootstrap 5, Bootstrap Icons, Chart.js.
- Backend: PHP 8.2+, Composer, Laravel 12, Laravel Sanctum, MySQL-compatible database (MySQL/MariaDB; TiDB is used in the documented Render deployment).
- PHP extensions: enable at least `pdo`, `pdo_mysql`, `mbstring`, `openssl`, `tokenizer`, `xml`, `ctype`, `json`, `fileinfo`, and `bcmath`; Laravel PDF generation may also need `gd`.
- Optional integrations: Stripe for online payments; SMTP/SendGrid for customer email; Redis/S3 only if configured for the target environment.

Use Node versions compatible with `rms-frontend/package.json`. The root `package-lock.json` is not the frontend dependency lockfile; install frontend dependencies from `rms-frontend`.

## 3. Repository structure

```text
restaurant-pos2/
├── rms-frontend/                 Vue 3 + Vite app
│   ├── src/
│   │   ├── assets/               Images, fonts, and CSS assets
│   │   ├── components/           Reusable UI, grouped by feature
│   │   ├── composables/          Reusable Vue composition logic
│   │   ├── config/               Frontend configuration and menu resources
│   │   ├── layouts/              Authenticated and Super Admin layouts
│   │   ├── router/               Routes and navigation guards
│   │   ├── services/             Axios/API feature clients
│   │   ├── stores/               Pinia auth, settings, and application state
│   │   ├── styles/               Feature and layout stylesheets
│   │   ├── utils/                Shared helpers
│   │   └── views/                Route-level screens
│   ├── index.html
│   ├── package.json
│   └── vite.config.js
├── rms-api/                      Laravel 12 API and server-rendered SPA shell
│   ├── app/
│   │   ├── Http/Controllers/     API, Central, Tenant, auth controllers
│   │   ├── Http/Middleware/      Tenant resolution, auth, and permissions
│   │   ├── Http/Resources/       JSON response resources
│   │   ├── Jobs/, Mail/          Background work and email
│   │   ├── Models/               Tenant and Central Eloquent models
│   │   ├── Observers/            Accounting and domain event hooks
│   │   ├── Providers/            Service bindings and accounting providers
│   │   ├── Services/             Business rules and domain workflows
│   │   └── Traits/               Shared model/controller behavior
│   ├── bootstrap/                Laravel app and middleware setup
│   ├── config/                   Framework and RMS configuration
│   ├── database/migrations/      Schema migrations
│   ├── database/seeders/         Tenant and Central seed data
│   ├── routes/api.php            API routes
│   ├── routes/web.php            SPA fallback and web routes
│   ├── storage/                  Logs, cache, sessions, generated files
│   ├── tests/                    PHPUnit tests
│   ├── .env.example              Backend environment template
│   ├── artisan
│   └── composer.json
├── render.yaml                   Render deployment blueprint
├── RENDER_DEPLOYMENT.md          Render/TiDB deployment notes
└── Restaurant Management System User Manual.txt
```

### Frontend feature locations

- `views/pos`, `components/pos`: POS flow and payment dialogs.
- `views/orders`, `components/orders`: order management and details.
- `views/kitchen`, `components/kitchen`: kitchen queue and ticket details.
- `views/inventory`, `components/inventory`: warehouse/restaurant stock, movement, recipes, transfer and wastage workflows.
- `views/staff`, `components/staff`: employee records, attendance and shift schedules.
- `components/reports`: operational and accounting report screens.
- `views/super-admin`, `components/super-admin`: platform administration.
- `services/`: frontend API clients; `stores/`: shared reactive state.

### Backend feature locations

- `routes/api.php`: endpoint registration; inspect route middleware and prefixes before changing access.
- `app/Http/Controllers/Api`: restaurant operations; `Central`: platform administration; `Tenant`: tenant entry/public landing page.
- `app/Services`: transaction logic and multi-step business rules. Prefer extending a relevant service over putting complex logic in a controller.
- `app/Models/Central`: platform-level entities. Other models generally use tenant context unless explicitly configured otherwise.
- `app/Http/Middleware/ResolveTenant.php` and `AuthenticateTenantApiToken.php`: tenant request setup and tenant authentication.
- `app/Http/Middleware/EnsureUserHasPermission.php`: permission enforcement.
- `database/migrations`: schema history; check tenant/central migration conventions before adding a migration.

## 4. Install prerequisites

Install the following on your development machine:

1. Git.
2. Node.js 22.18+ (or 24.12+) and npm.
3. PHP 8.2+ with the extensions listed above.
4. Composer 2.
5. A MySQL-compatible database and credentials. Use a dedicated local development database; do not point development at production.
6. Optional: Stripe test credentials and a mail provider, only if you need those integrations.

On Windows, XAMPP/Laragon can provide PHP and MySQL, but verify the PHP version and extensions from the same shell used for Composer.

## 5. Local setup

### 5.1 Backend

In PowerShell:

```powershell
cd rms-api
composer install
Copy-Item .env.example .env
php artisan key:generate
```

Edit `rms-api/.env` for your local database and application URLs. Important settings:

```dotenv
APP_ENV=local
APP_DEBUG=true
APP_URL=http://localhost:8000
FRONTEND_URL=http://localhost:5173
DB_CONNECTION=central
TENANCY_MODE=database
CENTRAL_DB_HOST=127.0.0.1
CENTRAL_DB_PORT=3306
CENTRAL_DB_DATABASE=restaurant_pos_dev
CENTRAL_DB_USERNAME=your_local_db_user
CENTRAL_DB_PASSWORD=your_local_db_password
```

This codebase configures the central connection with `CENTRAL_DB_*`. In `TENANCY_MODE=database`, tenant provisioning may create/use separate tenant databases; ensure your local database account has the permissions required by the tenant provisioning workflow. In `TENANCY_MODE=single_database`, tenant records are stored using the single-database/prefixed-table strategy used in the Render blueprint. Confirm the intended mode with your team before migrating or provisioning tenants.

Once the database and tenancy mode are correct, run:

```powershell
php artisan migrate
php artisan db:seed
```

The root `DatabaseSeeder` seeds expense categories and central subscription/payment-method records. It does not automatically seed a complete demo restaurant, menu, staff account, or tenant user. Use the team's approved development tenant/provisioning instructions or create one through the supported platform flow.

### 5.2 Frontend

In a second PowerShell window:

```powershell
cd rms-frontend
npm ci
npm run dev
```

Vite serves the app at `http://localhost:5173`. For a normal localhost setup, `src/services/api.js` targets the API at `http://localhost:8000/api` automatically. To override it, create `rms-frontend/.env.local`:

```dotenv
VITE_API_BASE_URL=http://localhost:8000/api
```

`VITE_API_ORIGIN` is also supported; the client appends `/api` to that origin. Do not set both unless you intentionally want `VITE_API_BASE_URL` to take precedence.

Open `http://localhost:5173`. Sign-in requires a configured tenant/user; a fresh schema alone does not create a usable restaurant login.

### 5.3 Start the backend

In `rms-api`:

```powershell
php artisan serve --host=0.0.0.0 --port=8000
```

Health endpoint: `http://localhost:8000/api/health` (checks API/database connectivity). Laravel also exposes `/up` for framework health.

## 6. Common commands

### Frontend (`rms-frontend`)

```powershell
npm ci                 # install exact lockfile dependencies
npm run dev            # development server
npm run build          # production build
npm run preview        # preview built assets
npm run lint           # runs lint scripts; note configured scripts include --fix
npm run format         # formats src files in place
```

Review changes before running `lint` or `format`: the configured lint scripts use `--fix` and can modify files.

### Backend (`rms-api`)

```powershell
composer install
php artisan route:list --path=api
php artisan migrate:status
php artisan migrate
php artisan db:seed
php artisan config:clear
php artisan cache:clear
php artisan test
```

The backend Composer `dev` script starts Laravel, a queue listener, log tailing, and Vite together, but it assumes Node dependencies are installed in `rms-api` and may not match the split frontend layout. The simplest local workflow is to run API and frontend separately as above.

## 7. Authentication, tenant routing, and permissions

- Tenant and Super Admin authentication are separate flows and use separate tokens in browser storage.
- Tenant API requests need a tenant context. Use a tenant key/domain route or supported tenant entry flow before logging in.
- `ResolveTenant` must run before tenant authentication and route model binding; preserve middleware priority when editing `bootstrap/app.php`.
- UI visibility is not the security boundary. Protect API actions with the appropriate permission middleware/policy as well.
- The sidebar filters pages by permissions and role; if a page is missing, check the user's role/permission seed or account configuration.
- Never use a real employee's account for development. Never commit `.env`, API keys, database passwords, access tokens, or customer data.

## 8. Environment configuration

Backend template: `rms-api/.env.example`. Frontend overrides: create `rms-frontend/.env.local` as needed.

Backend variables commonly needed:

- App: `APP_ENV`, `APP_DEBUG`, `APP_KEY`, `APP_URL`, `FRONTEND_URL`.
- Database: `DB_CONNECTION`, `TENANCY_MODE`, `CENTRAL_DB_HOST`, `CENTRAL_DB_PORT`, `CENTRAL_DB_DATABASE`, `CENTRAL_DB_USERNAME`, `CENTRAL_DB_PASSWORD`; optional `CENTRAL_DB_URL` and TLS variables for hosted DB.
- Integrations: `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`; mail/SendGrid settings if sending email.
- Central administrator seeding/deployment: `SUPER_ADMIN_NAME`, `SUPER_ADMIN_USERNAME`, `SUPER_ADMIN_EMAIL`, `SUPER_ADMIN_PASSWORD` when running the corresponding seeder/entrypoint.

Do not copy values from a developer's existing `.env` into docs, chat, commits, or screenshots. Treat SQL recovery dumps in the repository as sensitive data; do not import them into a local environment unless explicitly required and reviewed.

## 9. API and data flow

Typical request path:

```text
Vue view/component
  -> feature service in rms-frontend/src/services
  -> Axios client (token + API base URL)
  -> Laravel route in rms-api/routes/api.php
  -> tenant/central middleware and permission check
  -> controller
  -> service/model/database
  -> JSON resource/response
```

For a feature change, trace all layers before editing. Keep tenant records scoped to the resolved tenant; use Central models/connections only for platform-wide data. Use database transactions for multi-record financial, stock, or order changes, and preserve audit/accounting observers where applicable.

## 10. Migrations and seeders

- Read the migration history and model connection/tenant traits before changing schema.
- Never run migrations against production from a developer machine.
- Back up data before any non-local schema operation.
- The Composer `setup` script includes `php artisan migrate --force`; do not run it blindly against a shared database. Configure and inspect the target DB first.
- Seeders can update baseline central records; inspect them before rerunning against shared environments.
- Keep schema changes backward-compatible where possible and document any manual deployment step.

## 11. Build, tests, and quality checks

Before handing off a change, run relevant checks when appropriate:

- Frontend production compile: `cd rms-frontend; npm run build`.
- Backend tests: `cd rms-api; php artisan test`.
- API routes: `php artisan route:list --path=api`.
- For tenant-sensitive changes, manually check at least two tenant contexts and confirm data does not cross tenant boundaries.

Some existing test suites may require a configured database and environment; report setup limitations rather than changing shared/production data to make tests pass.

## 12. Troubleshooting

- API connection error: ensure `php artisan serve` is running on port 8000; verify `VITE_API_BASE_URL` and Laravel CORS settings.
- Database connection refused: verify MySQL service, host, port, database name, credentials, and `pdo_mysql`.
- Tenant page fails before sign-in: check the tenant key/domain and `ResolveTenant` setup; central tenant records must exist.
- Login succeeds but page is missing/forbidden: inspect user role, permission, route guard, and backend middleware.
- Migration fails: inspect tenancy mode and database grants; do not switch modes or drop tables as a quick fix.
- Vite host blocked: `rms-frontend/vite.config.js` lists allowed development hosts; add a deliberate local hostname there if needed.
- Stripe/email does not work: verify test keys/webhook configuration and provider setup; these are optional for the basic local workflow.

## 13. Deployment references

Render and TiDB setup, hosted environment variables, TLS, single-database tenant strategy, and data-migration cautions are documented in `RENDER_DEPLOYMENT.md` and `render.yaml`. Review both before deployment. Do not use the SQL recovery dumps as an automatic production migration.

## 14. Suggested first contribution workflow

1. Read this guide, `RENDER_DEPLOYMENT.md`, and the relevant feature's frontend/backend files.
2. Create a feature branch and configure isolated local DB credentials.
3. Trace routes, permission checks, services, models, migrations, and frontend API calls.
4. Implement the smallest coherent change and preserve tenant isolation/audit behavior.
5. Run relevant build/tests and inspect the git diff.
6. Document new environment variables, migrations, seed data, and manual steps in the change description.