-- Development only. The default query is read-only.
SELECT input_analis->>'$.source_table' AS method,
       COUNT(*) AS eligible,
       COUNT(DISTINCT CAST(input_analis->>'$.source_id' AS UNSIGNED)) AS unique_ids
FROM hasil_analisa_air
WHERE source_table IS NULL AND source_id IS NULL
  AND input_analis->>'$.source_table' IN ('colorimetri', 'titrimetri', 'gravimetri')
  AND (input_analis->>'$.source_id') REGEXP '^[1-9][0-9]{0,17}$'
GROUP BY method;

-- Only run the block below after checking the target database, backup,
-- unique source index and eligible = unique_ids. Stop on any SQL error.
-- Review changed_rows before committing. Repeat until eligible is zero.
/*
START TRANSACTION;
UPDATE hasil_analisa_air
SET source_table = input_analis->>'$.source_table',
    source_id = CAST(input_analis->>'$.source_id' AS UNSIGNED),
    input_analis = JSON_REMOVE(input_analis, '$.source_table', '$.source_id')
WHERE source_table IS NULL AND source_id IS NULL
  AND input_analis->>'$.source_table' IN ('colorimetri', 'titrimetri', 'gravimetri')
  AND (input_analis->>'$.source_id') REGEXP '^[1-9][0-9]{0,17}$'
ORDER BY id LIMIT 1000;
SELECT ROW_COUNT() AS changed_rows;
ROLLBACK;
-- Replace ROLLBACK with COMMIT only for an approved batch.
*/
