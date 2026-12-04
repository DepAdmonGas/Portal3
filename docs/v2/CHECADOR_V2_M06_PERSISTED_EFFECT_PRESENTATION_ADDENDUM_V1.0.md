# Checador V2 — M06 efectos persistidos en Portal3

**Estado:** APROBADO POR EL PROPIETARIO PARA LECTURA Y PRESENTACIÓN
**Aprobación expresa:** instrucción del propietario del 2026-12-04, tarea `PORTAL3-M06-ROOT-CAUSE-FINAL-FIX`.
**Ámbito:** proyección de efectos administrativos ya persistidos en asistencia diaria y semanal.

## 1. Alcance

Portal3 puede presentar los efectos M06 que el Motor/API haya persistido y vinculado a la evaluación vigente. No evalúa jornadas, no aplica ni revoca incidencias, no modifica marcaciones y no altera el resultado factual J1/J2. La adenda no autoriza escrituras adicionales ni cambios de esquema.

Esta adenda concilia únicamente la proyección de `AUTHORIZED_LATENESS` y `AUTHORIZED_EARLY_DEPARTURE` del P3-G §6. No modifica Architecture Freeze V1.0, J1, J2, Lector ni el código del API.

## 2. Retardo justificado

Portal3 presenta “Retardo justificado” sólo si coinciden el resultado vigente de la jornada, el cálculo J2 y la evaluación más reciente, cuyo estado persistido es `RETARDO`; la política, el segmento y la marcación de entrada referenciados existen y pertenecen a ese cálculo; y la aplicación enlaza la evaluación y jornada exactas con una incidencia M06 `AUTHORIZED_LATENESS` cuya aplicación está `APPLIED`, cuyo maestro y revisión actual están `ACTIVE`, y cuya revisión está aprobada.

Una incidencia pendiente, rechazada, cancelada, revocada, histórica, no aplicada o vinculada a otra evaluación no justifica el retardo. La tolerancia, marcación física y diferencia factual permanecen visibles según la presentación M01 vigente.

## 3. Salida anticipada justificada

Portal3 presenta “Salida justificada” sólo si J1 es `EXACT_PAIR`, J2 está `CALCULATED` y vigente para esa revisión, existe un segmento persistido del mismo J2 con `delta_salida_segundos < 0`, y la evaluación vigente enlaza una aplicación `APPLIED` a la jornada y fecha exactas. La aplicación debe corresponder a una incidencia `AUTHORIZED_EARLY_DEPARTURE` con maestro y revisión actual `ACTIVE` y revisión aprobada.

La marca física, el delta negativo y el cálculo J2 no se alteran ni se sustituyen. Una incidencia pendiente, rechazada, cancelada, revocada, histórica, no aplicada o vinculada a otro J2 no justifica la salida.

## 4. Otros efectos M06

Los estados persistidos `PERMISSION_APPLIED`, `VACATION_APPLIED` y `DISABILITY_APPLIED` pueden presentarse sólo desde la evaluación vigente que referencia el J2 vigente. No se derivan de la existencia de una incidencia ni de una etiqueta de categoría. No se muestran como aplicados cuando la evaluación está ausente, obsoleta, incompleta, contradictoria o no disponible.

## 5. Precedencia y consistencia

Ambigüedad de identidad o pareo, revisión humana pendiente, falta administrativa confirmada, errores críticos y estados de conflicto conservan su precedencia. Los resultados provisionales no se convierten en confirmados ni se suman a horas trabajadas. Asistencia semanal reutiliza siete lecturas diarias autorizadas y no vuelve a calcular los resultados.

Las escrituras, ACL, alcance, plazos, concurrencia, idempotencia e historial permanecen bajo sus contratos M06 vigentes. Esta adenda no cambia quién puede registrar, resolver, autorizar, rechazar o revocar una incidencia.
