# Aquilala System

**Web-Based Farm Supply Management System with Large Language Model** — built for the
Aquilala Irrigators Association Inc., Bulan, Sorsogon.

A role-based web application that replaces the association's manual logs and spreadsheets with a
shared product catalog, season-matched farm input recommendations, itemised cost quotations, and
harvest reporting — accessible from any modern browser.

**Live:** https://aquilala.me

---

## Tech Stack

| Layer          | Technology                                                   |
| -------------- | ------------------------------------------------------------ |
| Framework      | Laravel 12 (PHP 8.3.6)                                       |
| Database       | MySQL 8.0.46 via Eloquent ORM                                |
| Frontend       | Blade templates, Tailwind CSS, Alpine.js, Turbo              |
| Visualisation  | Chart.js                                                     |
| AI / LLM       | OpenRouter API — plain-language explanations of system output |
| PDF export     | barryvdh/laravel-dompdf (generated harvest reports)          |
| Web server     | nginx 1.24 + PHP-FPM 8.3 on Ubuntu 24.04                     |
| Hosting        | Microsoft Azure Virtual Machine (IaaS)                       |
| SSL            | Let's Encrypt / Certbot, auto-renewed                        |
| Tests          | PHPUnit 11.5                                                 |
| PWA            | Installable progressive web app with offline recovery page   |

## User Roles

Each role has its own dashboard and route space (`routes/web.php`, `role:` middleware).

| Role                   | Landing page after login | Purpose                                                                       |
| ---------------------- | ------------------------ | ----------------------------------------------------------------------------- |
| **Association Admin**  | `/admin/dashboard`       | Manages members, stores, users, crops and harvest reports                     |
| **Store Owner**        | `/store/dashboard`       | Manages their own product catalog, inventory, quotations and notifications    |
| **Farmer / Member**    | `/farmer/dashboard`      | Browses supplies, receives seasonal recommendations, generates quotations     |

## Core Features

1. **Rule-Based Seasonal Input Algorithm** — `app/Helpers/SeasonHelper.php` resolves the current
   season, and `app/Services/ProductRecommendationService.php` scores each product against that
   season, the product's `recommended_season` tag (`wet` / `dry` / `both`), the farmer's registered
   crops, and their harvest history. Every recommendation carries an explicit reason code —
   `planted_crop_match`, `crop_formula_match`, `season_fit` or `top_quoted` — so members can see
   *why* an input was suggested. Season rules are held as database records rather than hardcoded,
   so they can be maintained at `/store/formulas` without a code release.

2. **Product Catalog & Inventory** — products carry name, category, price, stock quantity,
   recommended season and status. Images are stored per product with generated thumbnails. Stock is
   adjusted from `/store/inventory`, and products use soft delete with a restorable trash view.

3. **CPQ-Inspired Cost Quotation** — `app/Services/CostQuotationEngine.php` prices a configured
   package from stored formulas and unit prices, writing `price_at_generation` onto the quotation so
   historical quotes stay accurate after a price change.

4. **Data Visualization** — Chart.js dashboards on the admin dashboard, the store inventory overview
   (`stockHealthChart`) and the harvest report summary. Chart instances are destroyed before
   re-creation so Turbo page caching cannot leave orphaned canvases.

5. **Supporting capabilities** — role-based authentication with account activation, harvest report
   generation with an AI insight panel, an AI demand assistant, member management with CSV/OCR
   import, notifications, and an installable PWA with an offline recovery page.

## Testing

```bash
php artisan test                        # full suite
php artisan test --filter=CostQuotation # single module
```

**906 tests passing, 5,824 assertions.**

The suite covers unit tests (pricing and season logic), integration tests driven through Laravel's
HTTP kernel against the database, and a regression gate that must pass before every deployment.

## Local Development

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

Requires PHP 8.3+, MySQL 8+, and Composer.

## Deployment

> **Read [`DEPLOYMENT_GUIDE.md`](DEPLOYMENT_GUIDE.md) before deploying.**
> It documents the Azure VM layout and the safe manual release procedure
> without storing private credentials.

Releases are pushed to `main` and pulled onto the server over SSH; there is no CI/CD pipeline yet,
so `php artisan test` must be run and must pass locally before the deploy commands are issued.

## Project Structure

```
app/Http/Controllers/   Route handlers, grouped by role
app/Services/           Domain logic (quotation engine, recommendations, analytics)
app/AI/                 LLM client, intent router, assistant prompts
database/seeders/       Roles, test access, reference data
resources/views/        Blade templates, grouped by role
tests/Feature/          End-to-end HTTP test cases
tests/Unit/             Isolated logic tests
```

## License

This project was developed as a capstone submission for the Aquilala Irrigators Association Inc.
