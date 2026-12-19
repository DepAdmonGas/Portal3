-- PER-02B dry-run only. Read-only SQL; no INSERT/UPDATE/DELETE.
-- Verify the active-state predicate against the current HR contract before using elsewhere.

-- The active-personnel predicate is verified in ChecadorAttendanceRosterService: estado=1.
-- 1) Aggregate active personnel by current canonical locality. Match the resolver's
--    supersedes_id semantics so replaced versions do not count as active roots.
SET @cutoff_utc := UTC_TIMESTAMP(6);
SELECT
    l.id AS locality_id,
    l.localidad AS locality_name,
    COUNT(*) AS active_personnel,
    SUM(COALESCE(h.history_versions, 0) = 0) AS without_membership_history,
    SUM(COALESCE(r.effective_root_count, 0) = 0) AS without_effective_membership_at_cutoff,
    SUM(COALESCE(r.effective_root_count, 0) > 1) AS multiple_effective_roots,
    SUM(COALESCE(r.effective_root_count, 0) = 1 AND r.effective_workplace_id <> p.id_estacion) AS current_locality_mismatch
FROM op_rh_personal p
LEFT JOIN op_rh_localidades l ON l.id = p.id_estacion
LEFT JOIN (
    SELECT worker_id, COUNT(*) AS history_versions
    FROM op_rh_personal_localidad_version
    WHERE recorded_at_utc <= @cutoff_utc
    GROUP BY worker_id
) h ON h.worker_id = p.id
LEFT JOIN (
    SELECT root.worker_id, COUNT(*) AS effective_root_count,
           MIN(root.workplace_id) AS effective_workplace_id
    FROM op_rh_personal_localidad_version root
    WHERE root.recorded_at_utc <= @cutoff_utc
      AND root.valid_from_utc <= @cutoff_utc
      AND (root.valid_to_utc IS NULL OR root.valid_to_utc > @cutoff_utc)
      AND NOT EXISTS (
          SELECT 1
          FROM op_rh_personal_localidad_version successor
          WHERE successor.worker_id = root.worker_id
            AND successor.supersedes_id = root.id
            AND successor.recorded_at_utc <= @cutoff_utc
      )
    GROUP BY root.worker_id
) r ON r.worker_id = p.id
WHERE p.estado = 1
GROUP BY l.id, l.localidad
ORDER BY l.id;

-- 2) Return only IDs and version metadata for unresolved roots or mismatches.
--    Do not select employee names or other personal information.
SELECT
    p.id AS worker_id,
    p.id_estacion AS current_locality_id,
    current_locality.localidad AS current_locality_name,
    history.id AS version_id,
    history.workplace_id AS version_locality_id,
    version_locality.localidad AS version_locality_name,
    history.valid_from_utc,
    history.valid_to_utc,
    history.recorded_at_utc,
    history.recorded_by,
    history.supersedes_id,
    NOT EXISTS (
        SELECT 1
        FROM op_rh_personal_localidad_version successor
        WHERE successor.worker_id = history.worker_id
          AND successor.supersedes_id = history.id
          AND successor.recorded_at_utc <= @cutoff_utc
    ) AS is_current_lineage_root
FROM op_rh_personal p
JOIN op_rh_personal_localidad_version history
  ON history.worker_id = p.id AND history.recorded_at_utc <= @cutoff_utc
LEFT JOIN op_rh_localidades current_locality ON current_locality.id = p.id_estacion
LEFT JOIN op_rh_localidades version_locality ON version_locality.id = history.workplace_id
WHERE p.estado = 1
  AND p.id IN (
      SELECT findings.worker_id
      FROM (
          SELECT p2.id AS worker_id, p2.id_estacion,
                 COUNT(root.id) AS effective_root_count,
                 MIN(root.workplace_id) AS effective_workplace_id
          FROM op_rh_personal p2
          LEFT JOIN op_rh_personal_localidad_version root
            ON root.worker_id = p2.id
           AND root.recorded_at_utc <= @cutoff_utc
           AND root.valid_from_utc <= @cutoff_utc
           AND (root.valid_to_utc IS NULL OR root.valid_to_utc > @cutoff_utc)
           AND NOT EXISTS (
               SELECT 1
               FROM op_rh_personal_localidad_version successor
               WHERE successor.worker_id = root.worker_id
                 AND successor.supersedes_id = root.id
                 AND successor.recorded_at_utc <= @cutoff_utc
           )
          WHERE p2.estado = 1
          GROUP BY p2.id, p2.id_estacion
          HAVING COUNT(root.id) > 1
             OR (COUNT(root.id) = 1 AND MIN(root.workplace_id) <> p2.id_estacion)
      ) findings
  )
ORDER BY p.id, history.id;

-- 3) Active staff whose station ID has no unique canonical locality mapping.
SELECT
    COUNT(*) AS active_personnel_without_unique_locality_mapping
FROM op_rh_personal p
LEFT JOIN op_rh_localidades l ON l.id = p.id_estacion
WHERE p.estado = 1
  AND (l.id IS NULL OR (SELECT COUNT(*) FROM op_rh_localidades x WHERE x.id = p.id_estacion) <> 1);

-- 4) Aggregate raw state distribution to make the active predicate reviewable.
SELECT estado, COUNT(*) AS personnel_count
FROM op_rh_personal
GROUP BY estado
ORDER BY estado;

-- 5) Initial configuration candidate inventory; no cadence is written here.
SELECT id AS locality_id, localidad AS locality_name, numlista
FROM op_rh_localidades
ORDER BY id;
