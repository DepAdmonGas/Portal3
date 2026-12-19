# CHECADOR AUTH-03 closeout — 2026-12-14

## Candidate and scope

This is a local, uncommitted certification record. Portal3 `work` was at `eabe2a7930e65511c1eb4b53cf530cf6009885b7`; API `work` was at `4a21f8dedeae36d62bf858899f349f535ff6d4bb`. Both worktrees already contained unrelated local changes. No staging, commit, push, deployment, production/Plesk access, or institutional database write occurred.

The reference manifest SHA256 supplied for this task (`3f7e1fe5d2cbc481f7f32c1966ff8ce16727d294fa1859f408a86dd11a91a8c8`) was verified before changes. The focused implementation, fixture, migration, runner, and regression inputs used for this closeout are pinned in [CHECADOR_AUTH03_CANDIDATE_MANIFEST_20261214.sha256](CHECADOR_AUTH03_CANDIDATE_MANIFEST_20261214.sha256). Verify its file entries from the Portal3 root with `sha256sum --check docs/v2/CHECADOR_AUTH03_CANDIDATE_MANIFEST_20261214.sha256`.

The earlier AUTH-03 implementation correction is in API `modelo/v2/journey/AdministrativeEvaluationService.php`: legacy separation validation had compared `creado_por_usuario_id` and `aprobado_por_usuario_id` on the same result revision. M06 correctly records the approver as the author of that result revision, so a valid correction by B approved by C was rejected. The projection now resolves the latest prior `PENDING_APPROVAL`/`RESOLVED` request revision for the same master and M11 policy, then validates separation against that request author. If no valid request is found, existing fail-closed validation remains. This residual closure did not modify API or production services; it changed only the isolated test runner, C01 fixture, G regression, closeout record, and manifest.

## Reproducible commands

Run from the Portal3 root. The runner uses the previously authorized Podman setup, PHP `8.3.37`, `mysqli`, `pdo_mysql`, `pcntl`, and a disposable MariaDB `10.11.19` instance with networking disabled. It mounts the Portal3 and API worktrees read-only; only the temporary fixture database is written.

```bash
tests/run_checador_auth03_f_g_isolated_mariadb.sh F
tests/run_checador_auth03_f_g_isolated_mariadb.sh G
```

The runner lints the actual Portal3 M06/responsibility services, the API `AdministrativeEvaluationService`, each E2E script, and the concurrency fixture in PHP 8.3.37 before executing the scenario. It also runs the API M11 batch regression and C01 SQL read against the isolated MariaDB. For C01, the socket-only database identity is verified before a PDO connection is attached to that exact disposable socket; the runner removes its temporary datadir on exit.

Other closeout commands:

```bash
# From the API root
php tests/v2_m06_incidence_write_cutover_tests.php

# Reproduce API M06 Cutover under the certified PHP 8.3.37 image
podman run --rm --network=none --userns=keep-id --user "$(id -u):$(id -g)" \
  --volume /home/silvinol/Proyectos/Portal3:/home/silvinol/Proyectos/Portal3:ro \
  --volume /home/silvinol/Proyectos/portal-api-v.1.0.1:/home/silvinol/Proyectos/portal-api-v.1.0.1:ro \
  --workdir /home/silvinol/Proyectos/portal-api-v.1.0.1 \
  --entrypoint php localhost/portal3-auth03-php83-test:20261214 \
  tests/v2_m06_incidence_write_cutover_tests.php

# From the Portal3 root; this runner executes AUTH-02B/C/D, M06 SQL, and PHP compatibility checks
tests/run_checador_auth02d_isolated_mariadb.sh

# Focused local Portal3 checks
php tests/checador_m06_context_integrity_regression.php
php tests/checador_m06_final_ux_regression.php
php tests/checador_m06_sql_incidence_regression.php
php tests/checador_m01_canonical_m11_read_regression.php
php tests/checador_m09_j1_projection_regression.php
php tests/checador_p04c_effective_schedule_regression.php
php tests/checador_p04d_journey_regression.php
php tests/checador_p04b_level2_window_regression.php
```

The last three test commands must be interpreted with the known limitations below. A PHP lint or a fixture result is not a Plesk certification.

## F01–F16 current results

All 16 stages passed in the current F run. F uses the real Portal3 incidence SQL service and the real API `AdministrativeEvaluationService`; it starts with additive AUTH schema installed but the locality never activated. The API consequently selects the legacy path and creates no AUTH approval evidence.

| ID | Scenario verified | Result |
|---|---|---|
| F01 | AUTH schema exists, locality has no responsibility activation; API reports `NEVER_ACTIVATED`. | PASS |
| F02 | Effective M11 policy and scheduled shift fixture resolve. | PASS |
| F03 | Invalid motive inputs are rejected without a write. | PASS |
| F04 | Legacy-path creation pins M11 policy without fabricated AUTH evidence. | PASS |
| F05 | Correction appends a policy-pinned pending revision. | PASS |
| F06 | Request author cannot approve their own correction. | PASS |
| F07 | A separate approver authorizes while the request motive is retained. | PASS |
| F08 | Removing a required AUTH integrity trigger produces `M06_AUTHORIZATION_SCHEMA_INCOMPLETE`; no application/evaluation row is written; fixture trigger is restored. | PASS |
| F09 | API applies the legacy M06 incidence through administrative evaluation. | PASS |
| F10 | Each revision records its actual author and the approval actor. | PASS |
| F11 | Out-of-locality write is rejected. | PASS |
| F12 | Legacy ACL path is selected and does not fabricate AUTH evidence. | PASS |
| F13 | Invalid historical provenance is rejected before application. | PASS |
| F14 | A synthetic incidence-2-equivalent with NULL policy is corrected through real M06, historically resolved, separately authorized, and applied by the real API; the original revision is unchanged. | PASS |
| F15 | Full reevaluation replay is idempotent: application/evaluation counts and application IDs remain stable. | PASS |
| F16 | Full content digest over all fixture raw-marking rows and columns is identical before and after. | PASS |

F14 preserved the original revision-row SHA256 `682fb0dff8c37857971a53f036dfae1678fd293b02c70cb2a066c12aef018fc3`. F16 covered all 8 raw fixture rows; the final exact-candidate run's initial and final SHA256 were both `056c6862d878b5009d3e278ed9c82420d28f3421f1896629bd3f2d1da50d0c24`.

## I01–I45 evidence correspondence

This table is deliberately evidence-based. `NOT RE-RUN` means prior reports are not represented as a current result. `PARTIAL` means an adjacent fail-closed check passed but the exact integration condition was not exercised end-to-end.

| ID | Current evidence / result |
|---|---|
| I01 | G `M06_CREATE` — PASS. |
| I02 | G `MOTIVE_REJECTIONS_NULL_EMPTY_BLANK_2001_INVALID_UTF8` — PASS (NULL included). |
| I03 | Same G motive rejection stage — PASS (empty/blank). |
| I04 | G `MOTIVE_EXACT_2000_ASCII_AND_MULTIBYTE` — PASS (exact 2000-byte readback). |
| I05 | G motive rejection stage — PASS (2001 bytes). |
| I06 | G motive stages — PASS (valid multibyte and invalid UTF-8). |
| I07 | G `M06_CORRECTION` — PASS. |
| I08 | G `M06_AUTHORIZE_C_EMPTY_NOTE_PRESERVES_MOTIVE` — PASS. |
| I09 | G `APPROVAL_NOTE_REJECT_REVOKE_EVIDENCE` — PASS for separate note and reject/revoke evidence. |
| I10 | G `REQUEST_PROVENANCE_B_TO_C`; F `F10_REVISION_AUTHORS_AND_APPROVER_PRESERVED` — PASS. |
| I11 | G `SEPARATION_B_CANNOT_AUTHORIZE` — PASS. |
| I12 | G `REQUEST_PROVENANCE_B_TO_C` — PASS, B corrects and C approves the referenced request. |
| I13 | G `SEPARATION_B_CANNOT_AUTHORIZE` — PASS. |
| I14 | G `I14_WRONG_REQUEST_REVISION_REFERENCE_REJECTED_NO_WRITE` — PASS. Direct execution of the real API `AdministrativeEvaluationService` evidence validator rejects request A when the approved result references correction B; evidence/application/link counts remain unchanged. |
| I15 | G `API_CROSS_INCIDENCE_REQUEST_REJECTED_NO_PARTIAL_APPLICATION` — PASS. Same-incidence wrong request reference is covered separately by I14. |
| I16 | G `HISTORICAL_AMBIGUITY_FAILS_CLOSED`; F `F13_HISTORICAL_INVALID_PROVENANCE_REJECTED_WITHOUT_APPLICATION` — PASS. |
| I17 | G `DIRECT_ACTIVATION_M06_AND_API` — PASS for explicit permitted direct mode without fabricated approver. |
| I18 | G `I18_DIRECT_ACTIVATION_PROHIBITED_BY_M11` — PASS. A real M06 create under `requires_direction=true` remains `PENDING_APPROVAL` and creates no application. |
| I19 | G `M06_GRANT_AND_LOCALITY_DENIAL` — PASS for no effective grant. |
| I20 | G `I20_INDIVIDUAL_DENIAL_PRECEDENCE_NO_WRITE` — PASS. A user DENY overrides an allowing position grant in the real M06 writer; all affected counts remain unchanged. |
| I21 | G `M06_GRANT_AND_LOCALITY_DENIAL`; F `F11_OUT_OF_LOCALITY_WRITE_REJECTED` — PASS. |
| I22 | F `F11`; G `WORKER_MULTILOCALITY_FAILS_CLOSED_NO_PARTIAL_AUTHORIZATION` — PASS for bounded WORKER scope. |
| I23 | G `WORKER_MULTILOCALITY_FAILS_CLOSED_NO_PARTIAL_AUTHORIZATION` — PASS. |
| I24 | G `I24_EXPIRED_CONFIGURATION_NO_LEGACY_FALLBACK_NO_WRITE` — PASS. The real resolver reports `CONFIGURATION_EXPIRED`; the real M06 writer denies without changing master/revision/evidence/application counts. |
| I25 | G `M06_GRANT_REVOKED_DURING_WRITE_REVALIDATED_BEFORE_PERSISTENCE` — PASS. |
| I26 | G `M06_RESPONSIBILITY_RACE_BARRIER_AND_IN_TRANSACTION_REVALIDATION` and `M06_RESPONSIBILITY_CHANGED_DURING_APPROVAL_REVALIDATED_BEFORE_COMMIT` — PASS. |
| I27 | G `M06_CONCURRENT_REVISION_SERIALIZATION` — PASS; stale concurrent writer denied. |
| I28 | G `APPROVAL_NOTE_REJECT_REVOKE_EVIDENCE` — PASS. |
| I29 | G `APPROVAL_NOTE_REJECT_REVOKE_EVIDENCE`, `RAW_FULL_CONTENT_PRESERVED_AFTER_REVOCATION` — PASS. |
| I30 | G `M06_EVIDENCE_FAILURE_ROLLBACK` — PASS; revision and evidence counts remain unchanged. |
| I31 | F `F14_HISTORICAL_CORRECTION_AUTHORIZED_WITH_ORIGINAL_PRESERVED` — PASS; resolved historical policy is attached to the new correction only. |
| I32 | G `API_HISTORICAL_RECOVERY_AND_POSITION_CHANGE` — PASS; persisted historical authorization remains valid after current position changes. |
| I33 | F `F12_LEGACY_ACL_PATH_SELECTED`, `I45_LEGACY_AUTH_DISABLED_NO_FABRICATED_EVIDENCE` — PASS. |
| I34 | G `I34_ACTIVATED_INVALID_CONFIGURATION_NO_LEGACY_FALLBACK_NO_WRITE` — PASS. An activated disposable locality with a corrupted configuration is rejected by the real resolver and M06 writer; no fallback or persistence occurs, and the fixture integrity trigger is restored. |
| I35 | G invalid same-incidence and cross-incidence API provenance cases — PASS. |
| I36 | G `API_M11_APPLY_M06` — PASS on an authorized M06 request/correction/approval chain. |
| I37 | F14 synthetic incidence-2-equivalent recovery — PASS; no real incidence was modified. |
| I38 | F15 and G `HISTORICAL_RECOVERY_IDEMPOTENT` — PASS. |
| I39 | F16 and G full-row digest checks — PASS for every fixture row and persisted column. |
| I40 | F14 original revision digest and G append-only request-link checks — PASS for the exercised history. |
| I41 | Current AUTH-02B B01–B25 and AUTH-02C R01–R47 are reported PASS by AUTH-02D D47/D48; AUTH-02D is 63/63 PASS. |
| I42 | Current M06 context 18/18, UX 48/48, SQL 86/86; F/G E2E M06 paths pass. |
| I43 | API M11 batch regression passes in both F/G runner invocations. |
| I44 | PARTIAL: J1 projection 10/10, P04C 31/31, P04D 41/41; Level 2 P04B is 28/30 with known P3B17/P3B19 failures. P04 level-1 snapshot is 30/32: P421 and P431 fail identically against published HEAD and the local candidate and are `PREEXISTING_CONFIRMED`, not AUTH regressions. No standalone J2 certification is claimed. |
| I45 | Locally CLOSED for the approved support envelope: F and G below are end-to-end PASS; A–E remain UNSUPPORTED (not re-run here and not treated as release-supported). New contract with an old consumer is UNSUPPORTED. |

### I45 compatibility classification

| Combination | Classification in this closeout | Evidence / operation policy |
|---|---|---|
| A. old Portal + old API + old schema | UNSUPPORTED | Not re-run; no current certification claim. |
| B. old Portal + old API + additive schema | UNSUPPORTED | Not re-run; no current certification claim. |
| C. old Portal + new API + old schema | UNSUPPORTED | Not re-run; no current certification claim. |
| D. old Portal + new API + additive schema | UNSUPPORTED | Not re-run; no current certification claim. |
| E. new Portal + old API + additive schema, AUTH inactive | UNSUPPORTED | Not re-run in this closeout. Do not treat as a safe deployment intermediate. |
| F. new Portal + new API + additive schema, locality never activated | SUPPORTED_WITH_AUTH_DISABLED | Current F end-to-end PASS; legacy authorization works without fabricated AUTH evidence. |
| G. new Portal + new API + additive schema, AUTH activated in disposable fixture | SUPPORTED | Current G end-to-end PASS; fixture only, no institutional activation. |
| New AUTH producer + old consumer | UNSUPPORTED | Never an approved operational combination. |

Required safe order remains additive schema → API → Portal3 → validate F/legacy operations → (only after separate institutional authorization) validate G in an authorized environment. No deployment or activation was performed.

## Focused regression results

- AUTH-02B/C/D isolated runner: PASS; D47 confirms B01–B25, D48 confirms R01–R47, D49 confirms M06, D50 confirms PHP 8.2/8.3/8.4 lint; D summary 63/63 PASS, 0 blocked.
- M06: context 18/18; final UX PHP 48/48; SQL 86/86; API M06 Cutover 13/13; isolated end-to-end M06 tests pass in F/G.
- M11: API batch regression passes in F/G on PHP 8.3.37/MariaDB 10.11.19.
- J1/Journey: M09 J1 projection 10/10; P04C 31/31; P04D 41/41; P3F provenance 35/35.
- Level 2: P04B remains 28/30 with known P3B17/P3B19 failures; neither was modified. P04 Level 1 is 30/32. Exact comparison against published HEAD and current candidate returns P421 `FAIL` / P431 `FAIL` for both. P421's broad `FALTA|AUSENTE` scan matches legitimate internal/explicit status text; P431 expects an older sentence while the view has equivalent uncertainty wording. Both are `PREEXISTING_CONFIRMED`; no AUTH-induced change was found, and Level 1/2, J1/J2, and Lector code were not changed.
- C01 root cause: the isolated render fixture included `workspace-journeys.php` before initializing the application session, so the CSRF helper reached `Session::store()` with `$_SESSION` unset. C01 now calls the real `Session::init()` with a temporary save path and removes its session file after rendering; no application session or authentication contract changed. The fixture's selector assertion also expected an obsolete `workplace_id` URL write; it now checks the current behavior: the shared selector persists authorized context through `/api/module-context/set` and Checador navigation removes the untrusted query scope. The isolated SQL read passed against the real C01 service: `78 PASS / 0 FAIL` in both F and G.
- P421/P431 baseline comparison: both `FAIL` on published `HEAD` and local candidate, with identical component conditions. Classification: `PREEXISTING_CONFIRMED`; no correction was made because it would exceed this task's scope.
- API M06 Cutover: PHP 8.3.37, isolated CGI route checks, `13 PASS / 0 FAIL`.
- `git diff --check` passed in both worktrees after these changes.

## Data integrity and concurrency

F and G run on separate disposable MariaDB 10.11.19 datadirs with `--network=none`, not on the institutional database. For each run, all 8 fixture raw-punch rows and their full column content were canonicalized and SHA256-hashed. Final F baseline/final: `056c6862d878b5009d3e278ed9c82420d28f3421f1896629bd3f2d1da50d0c24`. Final G baseline and repeated post-operation digests: `d811f02029de2fb54786f8216fb6f0daa5a35623665572c6dcf1186f70864696`. Corrections, approval, API application/replay, revocation, and concurrency left those fixture rows unchanged. These hashes are local fixture evidence, not a claim about production data.

G also exercises transactional rollback on evidence failure, stale revision serialization, grant revocation during a write, responsibility change during create/approval, immutable evidence links, cross-incidence request rejection, and multilocality fail-closed behavior. These tests do not control writers external to Portal3/API.

## Operational activation and rollback

Do not activate institutionally. The following blockers remain: external scope writers are not coordinated; `user_preprod` privileges are broad; effective SQL consumer identities and AUTH grants are pending; the deployed schema has not been reconciled; historical grant provenance remains unresolved; operational/owner acceptance is pending.

For a future authorized deployment, the procedure must: (1) suspend M06 writes, (2) pause the processor in a controlled way, (3) verify biometric ingestion continues, (4) install the additive migration, (5) update API and Portal3 as a coordinated pair, (6) validate F before resuming legacy operations, and (7) run G only in an authorized test environment before AUTH activation. This procedure is documentation only and was not executed.

`SAFE_ROLLBACK_TARGET=NO`: no verified recovery target exists. Before new provenance is persisted, rollback requires a tested paired code recovery while preserving the additive schema. After new provenance is persisted, an older API that cannot interpret it is not a safe rollback target. Do not delete tables, revisions, or evidence to simulate rollback.

## Readiness

- `I45_FINAL_RESULT=CLOSED_LOCALLY_FOR_F_AND_G`; A–E remain unsupported.
- `READY_FOR_AUTH_04=YES` for the local residual-test gate: F01–F16 and I45 F/G are certified, I14/I18/I20/I24/I34 now pass, C01 passes, and P421/P431 are classified as pre-existing. AUTH-04 was not started and requires a separate owner instruction.
- `READY_FOR_INSTITUTIONAL_ACTIVATION=NO`.
- No AUTH-04, publication, deployment, migration, or institutional activation was started.
