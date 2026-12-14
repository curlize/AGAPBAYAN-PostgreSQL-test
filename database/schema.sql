CREATE DATABASE IF NOT EXISTS agapbayan
CHARACTER SET utf8mb4
COLLATE utf8mb4_unicode_ci;

USE agapbayan;

-- =========================================================
-- 1. USERS
-- =========================================================

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(160) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin','health_worker','viewer')
        NOT NULL DEFAULT 'health_worker',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- =========================================================
-- 2. RESIDENTS
-- =========================================================

CREATE TABLE IF NOT EXISTS residents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    household_code VARCHAR(40) NULL,
    area VARCHAR(100) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- =========================================================
-- 3. HEALTH REPORTS
-- =========================================================

CREATE TABLE IF NOT EXISTS health_reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_type VARCHAR(100) NOT NULL,
    area VARCHAR(100) NOT NULL,
    description TEXT NOT NULL,
    report_source VARCHAR(80) DEFAULT 'Health worker',
    status ENUM('Pending','Reviewed','Resolved','Rejected')
        DEFAULT 'Pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_report_date(created_at),
    INDEX idx_report_area(area),
    INDEX idx_report_type(report_type)
);

-- =========================================================
-- 4. REPORT STATUS HISTORY
-- =========================================================

CREATE TABLE IF NOT EXISTS report_status_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_id INT NOT NULL,
    user_id INT NOT NULL,
    old_status ENUM('Pending','Reviewed','Resolved','Rejected') NOT NULL,
    new_status ENUM('Pending','Reviewed','Resolved','Rejected') NOT NULL,
    notes TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_history_report (report_id),
    INDEX idx_history_user (user_id),

    CONSTRAINT fk_history_report
        FOREIGN KEY (report_id)
        REFERENCES health_reports(id)
        ON DELETE CASCADE,

    CONSTRAINT fk_history_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE RESTRICT
);

-- =========================================================
-- 5. INVENTORY
-- =========================================================

CREATE TABLE IF NOT EXISTS inventory (
    id INT AUTO_INCREMENT PRIMARY KEY,
    item_name VARCHAR(160) NOT NULL,
    category ENUM('Medicine','Vaccine','Medical supply')
        NOT NULL DEFAULT 'Medicine',
    description TEXT NULL,
    dosage_strength VARCHAR(100) NULL,
    unit VARCHAR(50) NOT NULL DEFAULT 'Piece',
    quantity INT NOT NULL DEFAULT 0,
    reorder_level INT NOT NULL DEFAULT 0,
    expiry_date DATE NULL,
    manufacturer VARCHAR(160) NULL,
    storage_location VARCHAR(160) NULL,
    storage_instructions TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT NULL
        ON UPDATE CURRENT_TIMESTAMP
);

-- =========================================================
-- 6. INVENTORY SUPPLIERS
-- =========================================================

CREATE TABLE IF NOT EXISTS inventory_suppliers (
    id INT AUTO_INCREMENT PRIMARY KEY,
    supplier_name VARCHAR(160) NOT NULL,
    contact_person VARCHAR(120) NULL,
    phone VARCHAR(50) NULL,
    email VARCHAR(160) NULL,
    address TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- =========================================================
-- 7. INVENTORY BATCHES
-- =========================================================

CREATE TABLE IF NOT EXISTS inventory_batches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    inventory_id INT NOT NULL,
    supplier_id INT NULL,
    batch_number VARCHAR(100) NOT NULL,
    quantity INT NOT NULL DEFAULT 0,
    expiry_date DATE NULL,
    received_at DATE NOT NULL,

    INDEX idx_batch_inventory (inventory_id),
    INDEX idx_batch_supplier (supplier_id),
    INDEX idx_batch_expiry (expiry_date),

    CONSTRAINT fk_batch_inventory
        FOREIGN KEY (inventory_id)
        REFERENCES inventory(id),

    CONSTRAINT fk_batch_supplier
        FOREIGN KEY (supplier_id)
        REFERENCES inventory_suppliers(id)
        ON DELETE SET NULL
);

-- =========================================================
-- 8. INVENTORY TRANSACTIONS
-- =========================================================

CREATE TABLE IF NOT EXISTS inventory_transactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    inventory_id INT NOT NULL,
    batch_id INT NULL,
    supplier_id INT NULL,
    user_id INT NULL,
    transaction_type VARCHAR(50) NOT NULL,
    quantity INT NOT NULL DEFAULT 0,
    quantity_before INT NOT NULL DEFAULT 0,
    quantity_after INT NOT NULL DEFAULT 0,
    reference_no VARCHAR(100) NULL,
    notes TEXT NULL,
    transaction_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP,

    INDEX idx_transaction_inventory (inventory_id),
    INDEX idx_transaction_batch (batch_id),
    INDEX idx_transaction_date (transaction_date),

    CONSTRAINT fk_transaction_inventory
        FOREIGN KEY (inventory_id)
        REFERENCES inventory(id),

    CONSTRAINT fk_transaction_batch
        FOREIGN KEY (batch_id)
        REFERENCES inventory_batches(id)
        ON DELETE SET NULL,

    CONSTRAINT fk_transaction_supplier
        FOREIGN KEY (supplier_id)
        REFERENCES inventory_suppliers(id)
        ON DELETE SET NULL,

    CONSTRAINT fk_transaction_user
        FOREIGN KEY (user_id)
        REFERENCES users(id)
        ON DELETE SET NULL
);

-- =========================================================
-- 9. HEALTH SERVICES
-- =========================================================

CREATE TABLE IF NOT EXISTS health_services (
    id INT AUTO_INCREMENT PRIMARY KEY,
    service_name VARCHAR(160) NOT NULL,
    description TEXT NOT NULL,
    schedule VARCHAR(160) NULL,
    status ENUM('Available','Unavailable','Scheduled')
        DEFAULT 'Available',
    icon VARCHAR(80) DEFAULT 'fa-heart-pulse'
);

-- =========================================================
-- 10. ANNOUNCEMENTS
-- =========================================================

CREATE TABLE IF NOT EXISTS announcements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    publish_date DATE NOT NULL,
    status ENUM('Draft','Published','Archived')
        DEFAULT 'Published',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- =========================================================
-- 11. DEMO ADMIN ACCOUNT
-- Email: admin@agapbayan.local
-- Password: password
-- =========================================================

INSERT IGNORE INTO users (
    name,
    email,
    password_hash,
    role
)
VALUES (
    'System Administrator',
    'admin@agapbayan.local',
    '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi',
    'admin'
);

-- =========================================================
-- 12. DEMO RESIDENTS
-- =========================================================

INSERT INTO residents(household_code, area) VALUES
('HH-DEMO-001','Purok 1'),
('HH-DEMO-002','Purok 2'),
('HH-DEMO-003','Purok 3'),
('HH-DEMO-004','Purok 4'),
('HH-DEMO-005','Purok 1');

-- =========================================================
-- 13. DEMO HEALTH REPORTS
-- =========================================================

INSERT INTO health_reports(
    report_type,
    area,
    description,
    report_source,
    status,
    created_at
) VALUES
('Fever','Purok 1','Demo record for dashboard preview.','Health worker','Reviewed',DATE_SUB(NOW(),INTERVAL 5 DAY)),
('Cough','Purok 2','Demo record for dashboard preview.','Resident report','Pending',DATE_SUB(NOW(),INTERVAL 12 DAY)),
('Flu-like symptoms','Purok 3','Demo record for dashboard preview.','Health worker','Reviewed',DATE_SUB(NOW(),INTERVAL 22 DAY)),
('Fever','Purok 1','Demo record for dashboard preview.','Health worker','Pending',DATE_SUB(NOW(),INTERVAL 35 DAY)),
('Environmental concern','Purok 4','Demo environmental observation.','Community observation','Pending',DATE_SUB(NOW(),INTERVAL 45 DAY)),
('Diarrhea','Purok 2','Demo record for dashboard preview.','Health worker','Resolved',DATE_SUB(NOW(),INTERVAL 65 DAY)),
('Cough','Purok 3','Demo record for dashboard preview.','Resident report','Reviewed',DATE_SUB(NOW(),INTERVAL 90 DAY)),
('Fever','Purok 4','Demo record for dashboard preview.','Health worker','Reviewed',DATE_SUB(NOW(),INTERVAL 120 DAY));

-- =========================================================
-- 14. DEMO INVENTORY
-- =========================================================

INSERT INTO inventory(
    item_name,
    category,
    quantity,
    reorder_level,
    expiry_date
) VALUES
('Paracetamol 500mg','Medicine',45,50,DATE_ADD(CURDATE(),INTERVAL 240 DAY)),
('Oral Rehydration Salts','Medicine',120,30,DATE_ADD(CURDATE(),INTERVAL 180 DAY)),
('Amoxicillin 250mg','Medicine',18,25,DATE_ADD(CURDATE(),INTERVAL 40 DAY)),
('Measles Vaccine','Vaccine',22,20,DATE_ADD(CURDATE(),INTERVAL 25 DAY)),
('Disposable Syringes','Medical supply',200,50,DATE_ADD(CURDATE(),INTERVAL 365 DAY));

-- =========================================================
-- 15. DEMO HEALTH SERVICES
-- =========================================================

INSERT INTO health_services(
    service_name,
    description,
    schedule,
    status,
    icon
) VALUES
('Child Immunization','Routine childhood vaccination services. Confirm current eligibility and schedule with health personnel.','Monday–Friday · 8:00 AM–4:00 PM','Available','fa-syringe'),
('Maternal Health','Antenatal and maternal health information and referrals.','By appointment','Available','fa-person-pregnant'),
('Nutrition Program','Child growth monitoring and nutrition education.','Wednesday · 8:00 AM–12:00 PM','Available','fa-apple-whole'),
('Medical Consultation','Basic consultation and referral by authorized health personnel.','Monday–Friday · 8:00 AM–4:00 PM','Available','fa-stethoscope');

-- =========================================================
-- 16. DEMO ANNOUNCEMENTS
-- =========================================================

INSERT INTO announcements(
    title,
    body,
    publish_date,
    status
) VALUES
('Community Health Center Information','Please contact the barangay health center for the latest service schedules and requirements.',CURDATE(),'Published'),
('Vaccination Schedule Advisory','Residents are encouraged to verify the current vaccination schedule directly with health personnel.',DATE_SUB(CURDATE(),INTERVAL 3 DAY),'Published');

-- =========================================================
-- 17. INVENTORY OPENING BATCHES
-- Preserve initial inventory quantities
-- =========================================================

INSERT INTO inventory_batches (
    inventory_id,
    batch_number,
    quantity,
    expiry_date,
    received_at
)
SELECT
    i.id,
    CONCAT('OPENING-', i.id),
    i.quantity,
    i.expiry_date,
    CURDATE()
FROM inventory i
WHERE i.quantity > 0
AND NOT EXISTS (
    SELECT 1
    FROM inventory_batches b
    WHERE b.inventory_id = i.id
      AND b.batch_number = CONCAT('OPENING-', i.id)
);

-- =========================================================
-- 18. INVENTORY OPENING BALANCE TRANSACTIONS
-- =========================================================

INSERT INTO inventory_transactions (
    inventory_id,
    batch_id,
    transaction_type,
    quantity,
    quantity_before,
    quantity_after,
    notes
)
SELECT
    b.inventory_id,
    b.id,
    'Opening Balance',
    b.quantity,
    0,
    b.quantity,
    'Existing inventory quantity migrated to batch tracking'
FROM inventory_batches b
WHERE b.batch_number = CONCAT('OPENING-', b.inventory_id)
AND NOT EXISTS (
    SELECT 1
    FROM inventory_transactions t
    WHERE t.batch_id = b.id
      AND t.transaction_type = 'Opening Balance'
);

-- =========================================================
-- 19. UPDATE INVENTORY TOTAL QUANTITIES
-- =========================================================

UPDATE inventory i
LEFT JOIN (
    SELECT
        inventory_id,
        SUM(quantity) AS total_quantity,
        MIN(
            CASE
                WHEN quantity > 0 AND expiry_date IS NOT NULL
                THEN expiry_date
            END
        ) AS nearest_expiry
    FROM inventory_batches
    GROUP BY inventory_id
) b ON b.inventory_id = i.id
SET
    i.quantity = COALESCE(b.total_quantity, 0),
    i.expiry_date = b.nearest_expiry;

-- =========================================================
-- 20. POSTGRESQL ROLES & CREDENTIALS (ADDED)
-- =========================================================
DO $$
BEGIN
    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'agapbayan_auth_app') THEN
        CREATE ROLE agapbayan_auth_app WITH LOGIN PASSWORD 'agapbayan123';
    ELSE
        ALTER ROLE agapbayan_auth_app WITH LOGIN PASSWORD 'agapbayan123';
    END IF;

    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'agapbayan_admin_app') THEN
        CREATE ROLE agapbayan_admin_app WITH LOGIN PASSWORD 'agapbayan12345';
    ELSE
        ALTER ROLE agapbayan_admin_app WITH LOGIN PASSWORD 'agapbayan12345';
    END IF;

    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'agapbayan_worker_app') THEN
        CREATE ROLE agapbayan_worker_app WITH LOGIN PASSWORD 'systemadmin12345';
    ELSE
        ALTER ROLE agapbayan_worker_app WITH LOGIN PASSWORD 'systemadmin12345';
    END IF;

    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'agapbayan_resident_auth_app') THEN
        CREATE ROLE agapbayan_resident_auth_app WITH LOGIN PASSWORD 'resident12345';
    ELSE
        ALTER ROLE agapbayan_resident_auth_app WITH LOGIN PASSWORD 'resident12345';
    END IF;

    IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'agapbayan_guest_app') THEN
        CREATE ROLE agapbayan_guest_app WITH LOGIN PASSWORD 'agapbayanguest12345';
    ELSE
        ALTER ROLE agapbayan_guest_app WITH LOGIN PASSWORD 'agapbayanguest12345';
    END IF;
END
$$;

-- =========================================================
-- 21. POSTGRESQL ADDITIONAL TABLES & COLUMNS (ADDED)
-- =========================================================
ALTER TABLE public.users
    ADD COLUMN IF NOT EXISTS profile_picture VARCHAR(255) NULL;

ALTER TABLE public.health_reports
    ADD COLUMN IF NOT EXISTS resolution_notes TEXT,
    ADD COLUMN IF NOT EXISTS resident_id INT;

CREATE TABLE IF NOT EXISTS public.report_status_history (
    id SERIAL PRIMARY KEY,
    report_id INT NOT NULL REFERENCES public.health_reports(id) ON DELETE CASCADE,
    old_status VARCHAR(50),
    new_status VARCHAR(50) NOT NULL,
    notes TEXT,
    user_id INT REFERENCES public.users(id) ON DELETE SET NULL,
    created_at TIMESTAMP WITHOUT TIME ZONE DEFAULT NOW()
);

ALTER TABLE public.report_status_history
    ADD COLUMN IF NOT EXISTS user_id INT REFERENCES public.users(id) ON DELETE SET NULL;

CREATE TABLE IF NOT EXISTS public.guest_residents (
    id SERIAL PRIMARY KEY,
    full_name VARCHAR(150) NOT NULL,
    purok VARCHAR(50) NOT NULL,
    pin_hash TEXT NOT NULL,
    created_at TIMESTAMP WITHOUT TIME ZONE DEFAULT NOW()
);

CREATE UNIQUE INDEX IF NOT EXISTS idx_guest_residents_lower_name
    ON public.guest_residents (LOWER(full_name));

CREATE TABLE IF NOT EXISTS public.notifications (
    id SERIAL PRIMARY KEY,
    user_id INT NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
    type VARCHAR(50) NOT NULL DEFAULT 'info',
    title VARCHAR(150) NOT NULL,
    message TEXT NOT NULL,
    link VARCHAR(255) DEFAULT 'index.php',
    is_read BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMP WITHOUT TIME ZONE DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_notifications_user_read
    ON public.notifications (user_id, is_read, created_at DESC);

CREATE TABLE IF NOT EXISTS public.inventory_expiry_alerts (
    id SERIAL PRIMARY KEY,
    batch_id INT NOT NULL,
    alert_type VARCHAR(30) NOT NULL,
    alert_date DATE NOT NULL DEFAULT CURRENT_DATE,
    UNIQUE (batch_id, alert_type, alert_date)
);

-- =========================================================
-- 22. POSTGRESQL LOGIN & COMMUNITY REPORTS ROUTINES (ADDED)
-- =========================================================
DROP FUNCTION IF EXISTS public.get_login_account(VARCHAR);
CREATE FUNCTION public.get_login_account(p_email VARCHAR)
RETURNS TABLE (
    id INT,
    name VARCHAR,
    email VARCHAR,
    password_hash VARCHAR,
    role VARCHAR,
    profile_picture VARCHAR
)
LANGUAGE sql
SECURITY DEFINER
SET search_path = public
AS $$
    SELECT id, name, email, password_hash, role, profile_picture
    FROM public.users
    WHERE LOWER(email) = LOWER(TRIM(p_email))
    LIMIT 1;
$$;

CREATE OR REPLACE FUNCTION public.count_community_reports(
    p_search TEXT DEFAULT '',
    p_area VARCHAR DEFAULT '',
    p_status VARCHAR DEFAULT ''
)
RETURNS BIGINT
LANGUAGE sql
STABLE
AS $$
    SELECT COUNT(*)
    FROM public.health_reports
    WHERE (p_area = '' OR area = p_area)
      AND (p_status = '' OR status = p_status)
      AND (
          p_search = ''
          OR report_type ILIKE '%' || p_search || '%'
          OR area ILIKE '%' || p_search || '%'
          OR description ILIKE '%' || p_search || '%'
      );
$$;

CREATE OR REPLACE FUNCTION public.get_report_position(p_report_id INT)
RETURNS BIGINT
LANGUAGE sql
STABLE
AS $$
    SELECT pos - 1
    FROM (
        SELECT id, ROW_NUMBER() OVER (ORDER BY created_at DESC, id DESC) AS pos
        FROM public.health_reports
    ) ranked
    WHERE id = p_report_id
    LIMIT 1;
$$;

CREATE OR REPLACE FUNCTION public.get_community_reports(
    p_search TEXT DEFAULT '',
    p_area VARCHAR DEFAULT '',
    p_status VARCHAR DEFAULT '',
    p_limit INT DEFAULT 100,
    p_offset INT DEFAULT 0
)
RETURNS TABLE (
    id INT,
    report_type VARCHAR,
    area VARCHAR,
    description TEXT,
    report_source VARCHAR,
    status VARCHAR,
    resolution_notes TEXT,
    created_at TIMESTAMP WITHOUT TIME ZONE
)
LANGUAGE sql
STABLE
AS $$
    SELECT
        r.id,
        r.report_type,
        r.area,
        r.description,
        r.report_source,
        r.status,
        r.resolution_notes,
        r.created_at
    FROM public.health_reports r
    WHERE (p_area = '' OR r.area = p_area)
      AND (p_status = '' OR r.status = p_status)
      AND (
          p_search = ''
          OR r.report_type ILIKE '%' || p_search || '%'
          OR r.area ILIKE '%' || p_search || '%'
          OR r.description ILIKE '%' || p_search || '%'
      )
    ORDER BY r.created_at DESC, r.id DESC
    LIMIT p_limit OFFSET p_offset;
$$;

CREATE OR REPLACE FUNCTION public.get_report_status_counts()
RETURNS TABLE (
    status VARCHAR,
    total BIGINT
)
LANGUAGE sql
STABLE
AS $$
    SELECT COALESCE(status, 'Pending')::VARCHAR AS status, COUNT(*) AS total
    FROM public.health_reports
    GROUP BY COALESCE(status, 'Pending');
$$;

CREATE OR REPLACE FUNCTION public.get_report_history(p_report_id INT)
RETURNS TABLE (
    id INT,
    old_status VARCHAR,
    new_status VARCHAR,
    notes TEXT,
    user_name VARCHAR,
    created_at TIMESTAMP WITHOUT TIME ZONE
)
LANGUAGE sql
STABLE
AS $$
    SELECT
        h.id,
        h.old_status,
        h.new_status,
        h.notes,
        COALESCE(u.name, 'System')::VARCHAR AS user_name,
        h.created_at
    FROM public.report_status_history h
    LEFT JOIN public.users u ON u.id = h.user_id
    WHERE h.report_id = p_report_id
    ORDER BY h.created_at DESC, h.id DESC;
$$;

CREATE OR REPLACE PROCEDURE public.sp_create_health_report(
    p_report_type VARCHAR,
    p_area VARCHAR,
    p_description TEXT,
    p_report_source VARCHAR
)
LANGUAGE plpgsql
AS $$
BEGIN
    IF TRIM(COALESCE(p_report_type, '')) = '' OR TRIM(COALESCE(p_area, '')) = '' OR TRIM(COALESCE(p_description, '')) = '' THEN
        RAISE EXCEPTION 'Report category, area, and description are required.';
    END IF;

    INSERT INTO public.health_reports (report_type, area, description, report_source, status, created_at)
    VALUES (TRIM(p_report_type), TRIM(p_area), TRIM(p_description), COALESCE(NULLIF(TRIM(p_report_source), ''), 'Health worker'), 'Pending', NOW());
END;
$$;

CREATE OR REPLACE PROCEDURE public.sp_update_report_status(
    p_report_id INT,
    p_new_status VARCHAR,
    p_notes TEXT,
    p_user_id INT
)
LANGUAGE plpgsql
AS $$
DECLARE
    v_old_status VARCHAR;
BEGIN
    SELECT COALESCE(status, 'Pending') INTO v_old_status
    FROM public.health_reports
    WHERE id = p_report_id
    FOR UPDATE;

    IF NOT FOUND THEN
        RAISE EXCEPTION 'Report #% not found.', p_report_id;
    END IF;

    IF p_new_status IN ('Resolved', 'Rejected') AND TRIM(COALESCE(p_notes, '')) = '' THEN
        RAISE EXCEPTION 'Resolution notes are required when marking a report as %.', p_new_status;
    END IF;

    UPDATE public.health_reports
    SET status = p_new_status,
        resolution_notes = NULLIF(TRIM(COALESCE(p_notes, '')), '')
    WHERE id = p_report_id;

    INSERT INTO public.report_status_history (report_id, old_status, new_status, notes, user_id, created_at)
    VALUES (p_report_id, v_old_status, p_new_status, NULLIF(TRIM(COALESCE(p_notes, '')), ''), p_user_id, NOW());
END;
$$;

-- =========================================================
-- 23. POSTGRESQL GUEST PORTAL ROUTINES (ADDED)
-- =========================================================
DROP FUNCTION IF EXISTS public.get_public_health_services();
DROP FUNCTION IF EXISTS public.get_published_announcements();
DROP FUNCTION IF EXISTS public.register_guest_resident(VARCHAR, VARCHAR, VARCHAR);
DROP FUNCTION IF EXISTS public.get_guest_resident(VARCHAR);
DROP FUNCTION IF EXISTS public.get_resident_reports(INT);

CREATE FUNCTION public.get_public_health_services()
RETURNS TABLE (
    id INT,
    service_name VARCHAR,
    description TEXT,
    schedule VARCHAR,
    status VARCHAR,
    icon VARCHAR
)
LANGUAGE sql
SECURITY DEFINER
SET search_path = public
AS $$
    SELECT id, service_name, description, schedule, status, icon
    FROM public.health_services
    ORDER BY service_name;
$$;

CREATE FUNCTION public.get_published_announcements()
RETURNS TABLE (
    id INT,
    title VARCHAR,
    body TEXT,
    publish_date DATE,
    status VARCHAR
)
LANGUAGE sql
SECURITY DEFINER
SET search_path = public
AS $$
    SELECT id, title, body, publish_date, status
    FROM public.announcements
    WHERE status = 'Published'
    ORDER BY publish_date DESC, id DESC;
$$;

CREATE FUNCTION public.register_guest_resident(
    p_full_name VARCHAR,
    p_purok VARCHAR,
    p_pin_hash VARCHAR
)
RETURNS TABLE (
    id INT,
    full_name VARCHAR,
    purok VARCHAR
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public
AS $$
BEGIN
    IF EXISTS (SELECT 1 FROM public.guest_residents WHERE LOWER(guest_residents.full_name) = LOWER(TRIM(p_full_name))) THEN
        RETURN;
    END IF;

    RETURN QUERY
    INSERT INTO public.guest_residents (full_name, purok, pin_hash)
    VALUES (TRIM(p_full_name), TRIM(p_purok), p_pin_hash)
    RETURNING guest_residents.id, guest_residents.full_name, guest_residents.purok;
END;
$$;

CREATE FUNCTION public.get_guest_resident(p_full_name VARCHAR)
RETURNS TABLE (
    id INT,
    full_name VARCHAR,
    purok VARCHAR,
    pin_hash TEXT
)
LANGUAGE sql
SECURITY DEFINER
SET search_path = public
AS $$
    SELECT id, full_name, purok, pin_hash
    FROM public.guest_residents
    WHERE LOWER(full_name) = LOWER(TRIM(p_full_name))
    LIMIT 1;
$$;

CREATE FUNCTION public.get_resident_reports(p_resident_id INT)
RETURNS TABLE (
    id INT,
    report_type VARCHAR,
    area VARCHAR,
    description TEXT,
    status VARCHAR,
    resolution_notes TEXT,
    created_at TIMESTAMP WITHOUT TIME ZONE
)
LANGUAGE sql
SECURITY DEFINER
SET search_path = public
AS $$
    SELECT id, report_type, area, description, COALESCE(status, 'Pending')::VARCHAR, resolution_notes, created_at
    FROM public.health_reports
    WHERE resident_id = p_resident_id
    ORDER BY created_at DESC, id DESC;
$$;

CREATE OR REPLACE PROCEDURE public.sp_submit_guest_report(
    p_report_type VARCHAR,
    p_area VARCHAR,
    p_description TEXT,
    p_resident_id INT DEFAULT NULL
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = public
AS $$
DECLARE
    v_report_id INT;
BEGIN
    INSERT INTO public.health_reports (report_type, area, description, report_source, status, resident_id, created_at)
    VALUES (TRIM(p_report_type), TRIM(p_area), TRIM(p_description), 'Resident report', 'Pending', p_resident_id, NOW())
    RETURNING id INTO v_report_id;

    INSERT INTO public.notifications (user_id, type, title, message, link, is_read, created_at)
    SELECT
        u.id,
        'new_report',
        'New Community Report',
        TRIM(p_report_type) || ' reported in ' || TRIM(p_area) || '.',
        'health-reports.php?report_id=' || v_report_id,
        FALSE,
        NOW()
    FROM public.users u
    WHERE u.role IN ('admin', 'health_worker');
END;
$$;

-- =========================================================
-- 24. POSTGRESQL GRANTS & ROLE PERMISSIONS (ADDED)
-- =========================================================
GRANT CONNECT ON DATABASE agapbayan TO
    agapbayan_auth_app,
    agapbayan_worker_app,
    agapbayan_admin_app,
    agapbayan_resident_auth_app,
    agapbayan_guest_app;

GRANT USAGE ON SCHEMA public TO
    agapbayan_auth_app,
    agapbayan_worker_app,
    agapbayan_admin_app,
    agapbayan_resident_auth_app,
    agapbayan_guest_app;

GRANT EXECUTE ON FUNCTION public.get_login_account(VARCHAR)
    TO agapbayan_auth_app;

GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA public
    TO agapbayan_admin_app, agapbayan_worker_app;
GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA public
    TO agapbayan_admin_app, agapbayan_worker_app;
GRANT EXECUTE ON ALL FUNCTIONS IN SCHEMA public
    TO agapbayan_admin_app, agapbayan_worker_app;
GRANT EXECUTE ON ALL PROCEDURES IN SCHEMA public
    TO agapbayan_admin_app, agapbayan_worker_app;

GRANT EXECUTE ON FUNCTION public.get_public_health_services()
    TO agapbayan_guest_app, agapbayan_resident_auth_app;
GRANT EXECUTE ON FUNCTION public.get_published_announcements()
    TO agapbayan_guest_app, agapbayan_resident_auth_app;
GRANT EXECUTE ON FUNCTION public.register_guest_resident(VARCHAR, VARCHAR, VARCHAR)
    TO agapbayan_guest_app, agapbayan_resident_auth_app;
GRANT EXECUTE ON FUNCTION public.get_guest_resident(VARCHAR)
    TO agapbayan_guest_app, agapbayan_resident_auth_app;
GRANT EXECUTE ON FUNCTION public.get_resident_reports(INT)
    TO agapbayan_guest_app, agapbayan_resident_auth_app;
GRANT EXECUTE ON PROCEDURE public.sp_submit_guest_report(VARCHAR, VARCHAR, TEXT, INT)
    TO agapbayan_guest_app, agapbayan_resident_auth_app;