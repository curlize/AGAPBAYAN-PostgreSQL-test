# AGAPBAYAN

Barangay health information and resource management system for Barangay San
Francisco, Santo Tomas, Batangas.

## Requirements

- PHP 8.1+ with PDO PostgreSQL enabled
- PostgreSQL
- Apache (XAMPP is recommended for local PHP hosting)
- Internet access for the configured Leaflet, Chart.js, font, and icon CDNs

## PostgreSQL setup

1. Place the project under `C:\xampp\htdocs\` and configure Apache.
2. Provision the PostgreSQL database, tables, functions, procedures, and role
   permissions required by the application.
3. Store connection details outside the web root in
   `C:\xampp\agapbayan-private\database_credentials.php`. The file must return
   the host, port, database name, and credentials for the `auth`, `admin`,
   `health_worker`, `guest`, and `resident_auth` roles.
4. Open the project at `http://localhost/AGAPBAYAN-PostgreSQL-test/`.

`database/schema.sql` is a legacy MySQL script and is **not** a PostgreSQL
migration. It must not be imported into PostgreSQL. This workspace currently
does not contain the PostgreSQL schema or the definitions for the functions
and procedures used by the application, so those must be provisioned from the
maintained database deployment before the application can run against a fresh
database.

## Features

- PostgreSQL-backed staff login with role-specific database connections
- Staff dashboard, health reports, area-level mapping, and inventory
- Health service and announcement management
- Admin-only staff account management
- Guest services, schedules, announcements, report submission, and report
  tracking

## Operational notes

- Map coordinates and demonstration records are not a substitute for approved
  public-health data.
- Restrict resident and health-related records to authorized personnel.
- Change any sample/default credentials before deployment; do not use demo
  credentials in production.
- Apply appropriate privacy safeguards, backups, and access controls and
  comply with the Data Privacy Act of 2012 and applicable DOH/LGU requirements.
- This system does not diagnose, prescribe, or replace professional medical
  advice.
