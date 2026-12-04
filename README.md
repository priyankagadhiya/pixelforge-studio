# Pixelforge Studio

A Laravel + Inertia + Vue app for generating images through the Pixelforge API. Users are billed exactly what each generation costs plus a 25% margin, with all amounts stored as integer nanodollars.

## Stack

- Laravel 13, PHP 8.3+
- Inertia 3 with Vue 3 and TypeScript
- Tailwind CSS v4
- MySQL
- Pest, Larastan, Pint

## Local setup

Requirements: PHP 8.3+, Composer, Node 22+, MySQL 8.

```bash
git clone https://github.com/priyankagadhiya/pixelforge-studio.git
cd pixelforge-studio
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Create a MySQL database named `pixelforge_studio`, then fill in `.env`:

- `DB_USERNAME`, `DB_PASSWORD`
- `PIXELFORGE_API_KEY`, `PIXELFORGE_WEBHOOK_SECRET`, `PIXELFORGE_BASE_URL`

Run the migrations and start the dev servers:

```bash
php artisan migrate
composer dev
```

## Quality checks

```bash
composer lint      # Pint (Laravel preset)
composer analyse   # Larastan
composer test      # Pest
npm run build      # Frontend build
```
