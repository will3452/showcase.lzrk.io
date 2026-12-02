# William Galas Showcase

Laravel 13 portfolio with a Blade and Tailwind homepage, shareable work and note pages, and a private Filament dashboard. The public address is `showcase.lzrk.io`.

## Run locally

Use PHP 8.3 or newer, Composer 2, Node.js 24, and npm. The example environment uses SQLite.

```sh
composer install
cp env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan showcase:owner
php artisan filament:assets
npm ci
npm run build
php artisan serve
```

Open `http://127.0.0.1:8000` for the public site and `http://127.0.0.1:8000/admin` to sign in using the account you created. Use `npm run dev` in another terminal if you want to preview frontend changes as you edit.

The local `array` mailer simulates contact delivery in memory. Run `php artisan test` to check the app without sending email.

## Edit and publish content

- Edit work, notes, profile, availability, résumés, and awards in `/admin`. Saving changes creates or updates a private draft.
- Preview the saved draft, then publish it to update the public page. The page address stays the same across revisions.
- Restore an older published version as a draft from the record’s history. Review it and publish when ready.
- Pin a published agentic development note to place it above the latest published notes on the homepage.

## Automatic deployments

A push to `main` starts the **Build Hostinger release** workflow. GitHub Actions runs the tests, builds the frontend, and publishes a production archive and its checksum on the `deploy-<commit>` release. Hostinger’s cron job checks `main` every minute for a matching release, validates the archive, and deploys it when ready.

Hostinger keeps the production `.env` and writable storage in the site’s private `shared` directory. Each deployment links to those files and serves only the new release’s `public` directory. The archive contains application files and built assets. GitHub receives the public source and build artifacts.

For a new Hostinger installation, upload `scripts/deploy-hostinger.sh` to the site’s private root, beside `shared`, `releases`, and `public_html`. In **Advanced → Cron Jobs**, add a custom job that invokes the script with `/bin/bash` and its absolute path. The script expects `public_html` to be a symlink to the active release’s `public` directory. [Hostinger cron setup](https://www.hostinger.com/support/1583465-how-to-set-up-a-cron-job-at-hostinger/)

Read the GitHub Actions run for build failures and the Hostinger cron output for deployment failures. Hostinger restores the previous document root if the new release fails its live checks. Database changes apply before the document root switches, so use migrations that let the previous release continue to run.

## Initial Hostinger setup

1. Add `showcase.lzrk.io` in hPanel, point its DNS at the hosting target, and enable HTTPS. Confirm the hosting plan provides PHP 8.3 or newer, the PHP extensions Laravel requires, and MariaDB. Hostinger provides Composer 2 over SSH on Web Premium, Business, and Cloud plans. [Laravel server requirements](https://laravel.com/docs/13.x/deployment#server-requirements), [Hostinger MariaDB](https://www.hostinger.com/support/1583226-which-database-management-system-is-used-at-hostinger/), [Hostinger Composer](https://www.hostinger.com/support/5792078-how-to-use-composer-at-hostinger/)
2. Deploy the Laravel project from its Git repository into a private application directory. On a VPS, set the website document root to Laravel’s `public/` directory. On shared hosting, keep the application and `.env` outside the fixed document root. Copy the contents of Laravel’s `public/`, including `.htaccess`, into the document root. Put an `index.php` there that loads the app’s `public/index.php` using its actual filesystem path, for example `require dirname(__DIR__).'/showcase/public/index.php';` for sibling `public_html` and `showcase` directories. When updating the public files, retain that loader. Laravel’s `storage` and `bootstrap/cache` directories need to be writable by PHP. [Hostinger document root](https://www.hostinger.com/support/1583494-what-is-the-path-to-your-website-s-root-home-directory-and-how-to-change-it-in-hostinger/)
3. Create `.env` in the private application directory. Set `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://showcase.lzrk.io`, and `SESSION_SECURE_COOKIE=true`. Configure `DB_CONNECTION=mariadb` and the database host, name, user, and password from hPanel. Generate the `APP_KEY` on first installation and retain it through updates.
4. Set `MAIL_MAILER=smtp` along with your provider’s `MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, and `MAIL_PASSWORD`. Set `MAIL_FROM_ADDRESS` to the verified sender for that provider. `CONTACT_RECIPIENT` defaults to the contact address published on lzrk.io. The application uses the submitted address as the reply-to.
5. Install the PHP dependencies with `composer install --no-dev --prefer-dist --optimize-autoloader`, then generate the Filament public assets with `php artisan filament:assets`. Build the frontend with `npm ci` and `npm run build` locally or in CI if Node.js is unavailable on the host. Include the resulting `public/build` in the release. On shared hosting, copy the built assets and Filament assets to the document root as well.
6. Run `php artisan migrate --force`. Run `php artisan db:seed --force` on first installation to load the initial showcase content, then `php artisan showcase:owner` to provision the owner account. Run `php artisan optimize` after the environment is configured. Retain the database and `storage/app/private` across releases for published versions and their attachments.
7. Check the homepage, a published work or note page, and the owner login over HTTPS. Send a contact test to confirm receipt and the reply-to address.
