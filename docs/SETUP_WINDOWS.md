# HaulHub — Windows setup (HH-DEV01)

## 1. Install/check tools
Use official installers: Git https://git-scm.com/download/win ; Node.js 24 LTS https://nodejs.org/en/download/ ; PHP 8.4 and Composer via Laravel Herd https://herd.laravel.com/windows or https://windows.php.net/download/ and https://getcomposer.org/download/ ; Docker Desktop https://docs.docker.com/desktop/setup/install/windows-install/ . Docker Desktop requires a supported Windows version and WSL 2 (or another supported backend); follow the official requirements and licence terms. For WSL installation see https://learn.microsoft.com/windows/wsl/install . Restart Windows if prompted, launch Docker Desktop and wait until the engine is ready. VS Code is available at https://code.visualstudio.com/ .

In a new PowerShell terminal, from this repository root:
```
git --version
node --version
npm.cmd --version
php --version
composer --version
docker --version
docker compose version
php -m | Select-String "^pdo_pgsql$"
docker info
```
Optional check script: `powershell -NoProfile -File .\scripts\check-environment.ps1` (if script execution is blocked, use the individual commands instead). If PostgreSQL PDO is missing, `php --ini` identifies the active php.ini. Enable the installed `pdo_pgsql` extension there, reopen the terminal and recheck. Do not disable execution policy, TLS or certificate validation. Use `npm.cmd` in PowerShell if the npm.ps1 shim is restricted.

## 2. Local database
```
Copy-Item .env.example .env
```
Open `.env` in VS Code and replace the example password with a unique random alphanumeric password for local development. Do not commit or share it. Keep port 5433 unless occupied. Then:
```
docker compose config --quiet
docker compose up -d --wait postgres
docker compose ps
docker compose exec postgres pg_isready -U haulhub_dev -d haulhub_dev
docker compose exec postgres psql -U haulhub_dev -d haulhub_dev -c 'SELECT current_database(), current_user;'
```
Expected: service healthy, `haulhub_dev` database and role. If an existing volume was already initialised with different credentials, changing `.env` does not reset the database password. Do not delete volumes unless you intentionally want to discard local data. `docker compose down` stops the service without deleting its named volume. The bundled SQL in `docs/database` is reference material only; its live database and concurrency tests remain outstanding. Do not import it yet.

## 3. Frontend starter
In the repository root:
```
cd frontend
npm.cmd install
npm.cmd run typecheck
npm.cmd run build
npm.cmd run dev
```
Open http://127.0.0.1:5173 . Keep this terminal running. The starter is a small React/TypeScript engineering status page, not the migrated unified workspace. Commit the generated package-lock.json after installation; use npm ci on subsequent clean installs. The original complete demo is under prototype/preview.html.

## 4. Bootstrap Laravel (second terminal, root)
Ensure `backend/` does not exist first. This command requires internet access to Composer/Packagist:
```
composer create-project "laravel/laravel:^13.0" backend --no-scripts
cd backend
Copy-Item ..\backend-setup\local-env.example .env
```
Edit `backend/.env`: replace DB_PASSWORD with exactly the same local password in root `.env`; if the root port was changed, set DB_PORT accordingly. Use a unique password without spaces or special dotenv characters. Then:
```
composer dump-autoload
php artisan key:generate
php artisan config:clear
php artisan migrate
php artisan migrate:status
php artisan serve --host=127.0.0.1 --port=8000
```
Open http://127.0.0.1:8000/up ; Laravel's default health route should return HTTP 200 if application boot succeeds. In the frontend click Check backend. This verifies HTTP reachability only; successful migrate/migrate:status verifies the database connection. Only Laravel's default migrations are expected at this stage. If Composer creation fails partway through, inspect the partial backend folder before retrying; do not overwrite existing work. `composer.lock` should be committed. Do not commit backend/.env or vendor/.

## 5. GitHub (third terminal, root)
Create a new PRIVATE empty repository named `haulhub` at https://github.com/new . Do not select README, licence or gitignore on GitHub because this package already contains files. Run:
```
git init -b main
git add .
git --no-pager diff --cached --name-only
git status --short
git check-ignore .env backend/.env frontend/node_modules/example backend/vendor/example
```
Inspect staged paths; secrets and dependency directories must be absent. If Git identity is missing, configure it locally with your chosen name and verified email (`git config user.name "YOUR NAME"`, `git config user.email "YOUR EMAIL"`). Then:
```
git commit -m "Initialize HaulHub engineering foundation"
git remote add origin https://github.com/YOUR_USERNAME/haulhub.git
git push -u origin main
```
Replace YOUR_USERNAME before running the remote command. Git Credential Manager may open a browser for authentication. Do not paste tokens into commands or chat. If a remote already exists, inspect `git remote -v` before changing it. Do not force-push. If a pager opens, press `q`; `git --no-pager` avoids it. If `src refspec main does not match any` appears, check that the commit succeeded using `git log -1 --oneline` and that the branch is `main` using `git branch --show-current`.

## 6. Readiness gate
- Git, Node, npm, PHP, Composer and Docker available; pdo_pgsql enabled.
- Docker PostgreSQL healthy and query succeeds.
- React typecheck/build passes and page opens.
- Laravel default migrations succeed and /up returns HTTP 200.
- Initial commit pushed to private repository; no secrets tracked.
- Prototype remains runnable and previous planning files preserved.

Stop services with Ctrl+C in the frontend/backend terminals and `docker compose down` at the root. Restart with the same commands; avoid `down -v` unless deliberately deleting all local database data.
