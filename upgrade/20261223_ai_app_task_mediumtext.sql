-- Upgrade la_ai_app_task JSON summary columns from TEXT (64KB) to MEDIUMTEXT (16MB)
-- so multi-shot video reverse-prompt payloads (up to 24 shots) never fail with SQLSTATE 22001 / 1406.
ALTER TABLE `la_ai_app_task`
    MODIFY COLUMN `request_summary` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NULL,
    MODIFY COLUMN `result_summary` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci NULL;
