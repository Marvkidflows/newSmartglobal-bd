# Deployment (staging first — nothing here touches production)
Apply ONLY on top of `newSmartglobal-bd-main__8_` / `smartfrontzip-main__5_`.
1. Unzip the changed-files ZIP over the repository root; `composer dump-autoload -o`.
2. Back up the database. Set the Cloudinary environment exactly as in `CLOUDINARY_STORAGE.md` (and `FRONTEND_URL`). Keep `APP_KEY`.
3. `php -l` on changed files; `php artisan test --filter=Forms`; then the full suite. Fix failures before continuing.
4. `php artisan migrate` on a throw-away/staging database first. It adds only `registration_form_*` tables (incl. `timezone` and the archive columns); no existing table is altered. The migration files are `2026_11_26_100001` and `2026_11_26_100002`, so they sort after the messaging migration `2026_11_25_100001`.
5. `php artisan registration:verify-storage` — must pass (it exits 1 otherwise; use it as a deploy gate).
6. `php artisan registration:import-flyers`, then `php artisan registration:seed-forms --actor=<admin e-mail>`.
7. Existing documents on another disk: `registration:migrate-files --to=cloudinary --dry-run`, then for real; verify with `registration:verify-storage --check-rows`; delete old copies by hand only afterwards.
8. Frontend: `npm install && npm test && npm run build`.
9. Registration Team completes each draft → submits for approval → Management publishes.
Rollback: the migrations' `down()` drops only the `registration_form_*` tables.

## Migration notes (revision 3)
Migrations `2026_11_26_100001` / `100002` were edited in place (nothing has been deployed): they now include `timezone`, the archive columns, `registration_form_files.encrypted`, `registration_form_submissions.idempotency_key` with a unique `(form_id, idempotency_key)` index, and `RESTRICT` (not cascade) foreign keys from submissions/forms to their events, versions and files. **If you already ran an earlier revision's migrations on any database, roll those two back (`migrate:rollback --step=2`) before running these.** Always run `php artisan migrate --pretend` and a throw-away database first.
