-- Staging only: a separate database for the automated tests, so they never
-- touch staging data. Runs once, when the mysql-data volume is created;
-- scripts/run-tests.sh repeats it idempotently for volumes that already exist.
-- 'documents' must match DB_USERNAME in .env.staging.
CREATE DATABASE IF NOT EXISTS documents_test
    CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
GRANT ALL PRIVILEGES ON documents_test.* TO 'documents'@'%';
