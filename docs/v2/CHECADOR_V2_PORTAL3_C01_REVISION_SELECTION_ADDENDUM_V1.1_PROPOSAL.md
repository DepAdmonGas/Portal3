# CHECADOR V2 — PORTAL3 C01 REVISION SELECTION ADDENDUM V1.1

**Estado:** APPROVED BY PROJECT OWNER
**Aprobación del propietario registrada:** 2026-11-30
**Ámbito:** selección de revisiones P1/P2 en el lector SQL Portal3 C01
**Repositorio consumidor:** Portal3
**Aprobación:** explícita en la tarea `P3-02-C01-V1.1-APPROVAL-AND-IMPLEMENTATION`
**Fuente canónica:** API commit `c7aab640622fdb78d859fed4d4da4d230c976b91`; SHA-256 P1 `b5865e22ce5e2ddfaa505968ec981e735ee82667d58b7ceeec99b81fe4054d6a`

## 1. Propósito y límites

Este addendum aprobado sustituye únicamente la selección de la revisión P1 vigente definida en §6.2 de `CHECADOR_V2_PORTAL3_C01_SQL_PERSISTED_JOURNEY_READ_ADDENDUM_V1.0_PROPOSAL.md` por la regla del modelo físico canónico de pareo de API V2.

La propuesta no modifica ni interpreta de nuevo el Freeze de arquitectura, los contratos J1/J2, sus escritores, API V2, Lector, esquema, datos, permisos o transporte. Tampoco autoriza acceso HTTP Portal3 → API V2. Portal3 seguiría leyendo las proyecciones SQL persistidas según las autorizaciones vigentes. No constituye aprobación para PREPROD ni una declaración de readiness.

El propietario aprobó expresamente este addendum el 2026-11-30. Autoriza su formalización e implementación local Portal3 dentro de estos límites.

## 2. Evidencia canónica consultada

La revisión fue de solo lectura. El repositorio API estaba limpio al momento de la consulta y su commit HEAD era:

`c7aab640622fdb78d859fed4d4da4d230c976b91`

SHA-256 de documentos API consultados:

| Documento | Evidencia relevante | SHA-256 |
|---|---|---|
| `docs/architecture/CHECADOR_V2_ARCHITECTURE_FREEZE_V1.0.md` | Freeze de arquitectura revisado; no se propone modificarlo. | `87bf3e714f7358cbdace5c4f099573d77d9ecb9033328c706df5c5295304fd85` |
| `docs/architecture/CHECADOR_V2_JOURNEY_PAIRING_PHYSICAL_MODEL_V1.0.md` | §5.1–5.2; P1 append-only y lectura de mayor `revision_numero`. | `b5865e22ce5e2ddfaa505968ec981e735ee82667d58b7ceeec99b81fe4054d6a` |
| `docs/v2/CHECADOR_V2_JOURNEY_PAIRING_CONTRACT_V1.0.md` | Contrato J1 congelado; no se modifica. | `7cacdc6ca33cc478b0eb65103002784d95d03865f4cf76f99177dcf2cc4a31d5` |
| `docs/v2/CHECADOR_V2_JOURNEY_PAIRING_CONTRACT_V1.1.md` | Contrato J1 consultado; no redefine el modelo físico de selección ni autoriza cambios de API. | `f4f38f8b1618158511607183d90e99bf538e86a90e78df81fb1dc4784d9352a4` |
| `docs/architecture/CHECADOR_V2_JOURNEY_CALCULATION_PHYSICAL_MODEL_V1.0.md` | Modelo P2; revisión monotónica y FK explícita a la revisión P1. | `784d22fb9f2450315a841379190c6906bca9c9e88975daa98587356649af313a` |
| `docs/v2/CHECADOR_V2_JOURNEY_CALCULATION_CONTRACT_V1.0.md` | Contrato J2; P2 conserva la identidad exacta del P1 consumido. | `9e976213010f6787c05a43b5ebc7d6d2da313c104dda9a2d635e69e88f4d1f96` |

La regla física P1 de §5.2 es consultar por `id_jornada_programada`, ordenar `revision_numero DESC` y tomar una fila (`LIMIT 1`). §5.1 conserva las revisiones previas y define la secuencia de revisión como monotónica. El DDL declara `supercedido_por_id` como puntero opcional y nullable; no requiere una cadena completa para elegir la revisión actual.

La implementación canónica consultada concuerda con esa regla: el escritor J1 obtiene `MAX(revision_numero) + 1` e inserta el encabezado sin asignar `supercedido_por_id`, dejándolo NULL. El escritor J2 recibe un ID de encabezado P1 explícito y persiste ese mismo ID en `id_pareo_jornada`. Esta observación de código confirma comportamiento en el commit citado; el modelo físico continúa siendo la fuente normativa de la regla de lectura.

## 3. Contradicción con C01 V1.0

C01 V1.0 §6.2 dispone que P1 vigente sea la revisión con mayor `revision_numero` que tenga `supercedido_por_id IS NULL`, exige exactamente una y declara no verificable el pareo si la cadena de punteros está rota. Esa condición hace depender la selección de un enlace que el modelo físico no declara obligatorio y puede descartar revisiones válidas persistidas por el escritor canónico.

La contradicción queda confirmada entre la regla de selección del lector y el modelo físico/escritor de API. Esta propuesta concilia sólo el comportamiento consumidor de C01; no altera la fuente API ni resuelve por inferencia otros contratos congelados.

## 4. Regla aprobada para P1

1. Consultar los encabezados P1 por `id_jornada_programada` de la jornada autorizada y conservar la coincidencia exacta de `id_personal`, `id_estacion` y `fecha_jornada_local` que exige C01 V1.0.
2. La revisión actual es la fila válida con el mayor `revision_numero` para esa jornada. `supercedido_por_id` no es filtro de selección y una cadena completa de punteros no es requisito.
3. NULL en `supercedido_por_id` es válido para cualquier revisión, incluso la más reciente. El campo puede presentarse como dato persistido, pero no decide qué revisión se consume.
4. Si hay empate en el máximo, números de revisión duplicados, ID/revisión inválidos o discrepancia de identidad entre jornada y P1, no elegir una fila arbitrariamente: marcar el resultado no verificable y fallar de forma segura. Las restricciones únicas del esquema no sustituyen estas comprobaciones en el lector.
5. Mantener todas las revisiones históricas en modo lectura. No actualizar, completar ni eliminar punteros o filas desde Portal3.

## 5. Regla aprobada para P2

La regla de C01 V1.0 §6.4 se conserva y se precisa con el modelo físico J2:

1. Primero determinar el ID de la revisión P1 actual conforme a §4 de este addendum.
2. Asociar P2 únicamente mediante `op_rh_v2_calculos_jornada.id_pareo_jornada = <id exacto del P1 actual>`, validando además identidad de jornada, trabajador, localidad y fecha.
3. Entre las filas P2 válidas asociadas a ese P1 exacto, elegir la de mayor `revision_numero` conforme al modelo J2. Empates o inconsistencias de identidad se marcan no verificables y no se resuelven por conveniencia.
4. Si no hay P2 exactamente asociado al P1 actual, mostrar el estado neutral/pending previsto por C01. No reutilizar una revisión P2 ligada a un P1 anterior, aunque sea la única disponible.
5. Conservar todo el historial P2 en modo lectura; no recalcular ni modificar resultados persistidos.

## 6. Texto sustituido y conservación de C01 V1.0

Queda sustituida exclusivamente C01 V1.0 §6.2 por la regla P1 de §4 de este addendum. C01 V1.0 §6.4 se reafirma y su asociación exacta P2 se precisa por §5. No se sustituye ninguna otra cláusula de C01 V1.0.

En particular, §6.3 (identidad de jornada/P1 y alcance de segmentos), §6.5 (retención/historial) y §6.6 (presentación de estados y valores persistidos) permanecen vigentes sin cambios. El documento C01 V1.0 se conserva íntegro como antecedente histórico; este addendum registra una revisión posterior y limitada.

## 7. Casos de aceptación de la implementación

Estos casos definen el resultado esperado de la implementación autorizada. La matriz de validación y sus resultados se reportan con la entrega de esta tarea.

| Caso | Filas relevantes | Resultado esperado |
|---|---|---|
| Revisiones P1 históricas con puntero nulo | Jornada 9: IDs P1 10, 14, 15 y 16; revisiones 1–4; todos `supercedido_por_id = NULL` | P1 ID 16/revisión 4 es la actual; conservar las cuatro filas históricas. |
| P2 vinculado a P1 actual | P2 tiene `id_pareo_jornada = 16` y las claves de identidad coinciden | Mostrar la revisión P2 válida más alta para ese P1 exacto. |
| Sólo existe P2 de P1 anterior | P2 vinculado a ID 15; no hay P2 vinculado a ID 16 | Resultado P2 neutral/pending; no reutilizar P2 de ID 15. |
| Máximo P1 ambiguo | Dos filas de la misma jornada comparten `revision_numero = 4` | P1 no verificable; no seleccionar por ID, timestamp ni orden incidental. |
| Excedente conservado | Un segmento de entrada/salida más seis marcaciones excedentes asociadas en la revisión actual | Presentar asociaciones y excedentes persistidos sin reconstruir ni reasignar eventos. |

## 8. Alcance de implementación autorizado

La implementación autorizada queda limitada al lector C01 y su cobertura: selección P1 por máxima revisión válida; asociación P2 por ID P1 exacto y máxima revisión P2; preservar historial, excedentes, autorización de servidor y manejo neutral/no verificable. La lectura MariaDB local autorizada se distingue de fixtures aislados y de cualquier evidencia PREPROD.

La autorización no incluye migraciones, escrituras en API, cambios de esquema, cambios al Freeze, ni operaciones en PREPROD.

## 9. Registro de estado

- **DOCUMENTO CANÓNICO ENCONTRADO:** YES.
- **SHA-256 DEL MODELO FÍSICO P1:** `b5865e22ce5e2ddfaa505968ec981e735ee82667d58b7ceeec99b81fe4054d6a`.
- **COMMIT FUENTE API:** `c7aab640622fdb78d859fed4d4da4d230c976b91`.
- **REGLA CANÓNICA DE REVISIÓN:** mayor `revision_numero` para la jornada, descendente; las revisiones anteriores se conservan.
- **`supercedido_por_id` NULL PERMITIDO:** YES; puntero opcional, no requisito de selección/cadena.
- **CONTRADICCIÓN C01 V1.0 CONFIRMADA:** YES; §6.2 exigía cabeza única con puntero NULL y validación de cadena.
- **ASOCIACIÓN P2 EXACTA PRESERVADA:** YES; por `id_pareo_jornada` al P1 actual elegido.
- **FREEZE DE ARQUITECTURA MODIFICADO:** NO.
- **CLÁUSULA C01 SUSTITUIDA:** únicamente V1.0 §6.2; §6.4 se reafirma y precisa sin sustituirla.
- **APROBACIÓN DEL PROPIETARIO:** registrada explícitamente el 2026-11-30.
- **IMPLEMENTACIÓN:** autorizada para Portal3 bajo el alcance de este addendum.
- **PREPROD READY:** NO DETERMINADO / NO DECLARADO.
- **BLOQUEOS CONTRACTUALES:** ninguno para el slice aprobado; PREPROD requiere verificación independiente y no está autorizado por este addendum.
