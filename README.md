# Roderick Steak House — Backend API

> **Live Website (No Local Setup Needed):** [https://roderick-steakhouse.vercel.app](https://roderick-steakhouse.vercel.app)
>
> _Use the link above to explore the deployed app directly. Follow the instructions below only if you want to run it locally._

## Overview

Laravel 12 REST API for **Roderick Steak House**, an online table reservation, meal pre-order, demo card checkout, and kitchen inventory management system backed by **Supabase PostgreSQL 17**.

### What This API Handles

- **Authentication & Roles (RBAC)**: Customer registration, login, and role-based access (`customer`, `staff`, `admin`) using Laravel Sanctum Bearer tokens.
- **Database-Driven Booking & Inventory Logic**: Core write operations run through PostgreSQL Stored Procedures, Views, Triggers, and Custom Exception Handling (`RSH01`–`RSH08`):
    - **5 Views**: `vw_public_menu`, `vw_dining_area_summary`, `vw_reservation_details` (auto-computes `seating_phase` in `Asia/Manila` time), `vw_admin_dashboard_stats`, `vw_inventory_status`
    - **4 Stored Procedures**: `sp_create_reservation`, `sp_void_reservation`, `sp_reassign_reservation_table`, `sp_adjust_inventory`
    - **12 Triggers**: 1:1 menu-to-inventory integrity, automatic `updated_at`, table maintenance guard (`RSH04`), and automatic `audit_logs` tracking
- **Demo Card Checkout**: Instant simulated card confirmation (card inputs are validated only and never stored in the database).
- **Menu Image Storage**: Cloudflare R2 (S3-compatible) upload support for dish photos.

---

## Quick Setup (Windows)

### Option 1 — One-Click Installer (`setup.bat`)

1. Place your `.env` file inside this folder (`RoderickSteakhouse-BE/.env`).
2. Double-click **`setup.bat`**.
    - Automatically installs **PHP 8.3** (if missing), enables required PostgreSQL & Laravel extensions (`pdo_pgsql`, `pgsql`, `openssl`, `mbstring`, `curl`, `fileinfo`, `zip`), configures SSL CA certificates, installs **Composer** (if missing), and runs `composer install`.
    - Does **not** create or modify `.env`.
3. Open a **new terminal** in this folder and start the server:
    ```bash
    php artisan serve
    ```
    The API will run at `http://127.0.0.1:8000`.

### Option 2 — Manual Setup

**Prerequisites**: PHP 8.2+ (with `pdo_pgsql` enabled) and Composer.

1. Place the provided `.env` file inside this folder (`RoderickSteakhouse-BE/.env`).
2. Run:
    ```bash
    composer install
    php artisan serve
    ```

---

## Fresh Database Setup (PostgreSQL 17)

If setting up a brand-new empty PostgreSQL database from the submission SQL files, run them in this exact order:

1. `03_roderick_database.sql` — tables & indexes
2. `03b_roderick_seeders.sql` — roles, dining zones, 30 tables, 27 menu/inventory items, and 3 demo accounts
3. `04_roderick_programmability.sql` — views, helper functions, stored procedures, triggers, and exception handling

### Demo Accounts (Seeded Password: `demo1234`)

| Role     | Name             | Email                        |
| -------- | ---------------- | ---------------------------- |
| Customer | AJ Aviles        | `aj.aviles@gmail.com`        |
| Staff    | Kurt Redondo     | `kurt.redondo@gmail.com`     |
| Admin    | Roderick Orfella | `roderick.orfella@gmail.com` |

---

## Running Alongside the Frontend

Start this backend first (`php artisan serve` on port `8000`), then start `RoderickSteakhouse-FE` (`npm run dev` on port `5173`). Vite automatically proxies `/api` requests to `http://127.0.0.1:8000`.
