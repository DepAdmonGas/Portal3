<?php

declare(strict_types=1);

namespace App\Services;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Corporate and technical XLSX exporter for REP-01 and NOM-01 using PhpSpreadsheet.
 *
 * Integrity rules (§3):
 * - Duration cells are numeric day fractions (seconds / 86400) with format [h]:mm.
 * - Decimal hour cells are numeric floats (seconds / 3600) with format 0.00.
 * - Unknown / NULL durations are written as "No determinado" (never fake 00:00).
 * - ALL duration/decimal total cells use =IF(COUNT(range)=0,"No determinado",SUM(range))
 *   so empty/undetermined columns NEVER produce false 0:00 or 0.00 totals.
 * - Totals rows explicitly reflect canonical completeness (Completo / Parcial / Sin cálculos acreditados).
 * - All text cells are sanitized against spreadsheet formula injection.
 */
final class ChecadorIntegralExcelExporter
{
    private const COLOR_PRIMARY_BG = '1B4F72';   // ADMON GAS dark institutional blue
    private const COLOR_SECONDARY_BG = '2E6DA4'; // Secondary corporate table blue
    private const COLOR_BANNER_BG = 'EAF2F8';
    private const COLOR_ZEBRA_BG = 'F8FAFC';
    private const COLOR_TOTAL_BG = 'D6EAF8';
    private const COLOR_WARN_BG = 'FFF3CD';
    private const COLOR_BORDER = 'D0D7DE';

    /**
     * REP-01 Corporate Assistance Workbook (5 executive sheets — §5).
     *
     * @param array<string,mixed> $dataset
     */
    public static function buildCorporateIntegralWorkbook(array $dataset): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('ADMON GAS — Portal3')
            ->setTitle('Reporte corporativo de asistencia (REP-01)')
            ->setSubject('Control operativo de asistencia en horas')
            ->setDescription('Exportación corporativa de solo lectura en horas ([h]:mm).');

        $s1 = $spreadsheet->getActiveSheet();
        $s1->setTitle('Resumen ejecutivo');
        self::populateExecutiveSummarySheet($s1, $dataset, 'REPORTE CORPORATIVO DE ASISTENCIA', false);

        $s2 = $spreadsheet->createSheet();
        $s2->setTitle('Personal');
        self::populateCorporatePersonnelSheet($s2, $dataset);

        $s3 = $spreadsheet->createSheet();
        $s3->setTitle('Detalle diario');
        self::populateCorporateDailySheet($s3, $dataset, false);

        $s4 = $spreadsheet->createSheet();
        $s4->setTitle('Incidencias');
        self::populateCorporateIncidencesSheet($s4, $dataset);

        $s5 = $spreadsheet->createSheet();
        $s5->setTitle('Marcaciones');
        self::populateCorporatePunchesSheet($s5, $dataset);

        $spreadsheet->setActiveSheetIndex(0);
        return $spreadsheet;
    }

    /**
     * REP-01C Technical Detailed Workbook (7 sheets preserved — §5).
     *
     * @param array<string,mixed> $dataset
     */
    public static function buildIntegralWorkbook(array $dataset): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('ADMON GAS — Portal3')
            ->setTitle('Reporte técnico integral de asistencia y jornadas (REP-01)')
            ->setSubject('Evidencia técnica completa de asistencia en horas')
            ->setDescription('Exportación técnica de 7 hojas con revisiones efectivas en horas ([h]:mm).');

        $s1 = $spreadsheet->getActiveSheet();
        $s1->setTitle('Resumen general');
        self::populateTechnicalSummarySheet($s1, $dataset);

        $s2 = $spreadsheet->createSheet();
        $s2->setTitle('Asistencia diaria');
        self::populateTechnicalDailySheet($s2, $dataset, false);

        $s3 = $spreadsheet->createSheet();
        $s3->setTitle('Marcaciones originales');
        self::populateRawPunchesSheet($s3, $dataset);

        $s4 = $spreadsheet->createSheet();
        $s4->setTitle('Jornadas y descansos');
        self::populateJourneysAndRestsSheet($s4, $dataset);

        $s5 = $spreadsheet->createSheet();
        $s5->setTitle('Incidencias');
        self::populateTechnicalIncidencesSheet($s5, $dataset);

        $s6 = $spreadsheet->createSheet();
        $s6->setTitle('Cumplimiento laboral');
        self::populateLaborComplianceSheet($s6, $dataset);

        $s7 = $spreadsheet->createSheet();
        $s7->setTitle('Trazabilidad');
        self::populateTraceabilitySheet($s7, $dataset, 'Reporte técnico integral de asistencia (REP-01)');

        $spreadsheet->setActiveSheetIndex(0);
        return $spreadsheet;
    }

    /**
     * NOM-01 Corporate Payroll Workbook (4 clean sheets — §7, zero monetary amounts).
     *
     * @param array<string,mixed> $dataset
     */
    public static function buildPayrollWorkbook(array $dataset): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('ADMON GAS — Portal3')
            ->setTitle('Reporte corporativo de Nómina y asistencia (NOM-01)')
            ->setSubject('Preparación informativa no monetaria de nómina en horas')
            ->setDescription('Exportación corporativa de 4 hojas en [h]:mm y decimales selectivos (sin salarios ni deducciones).');

        $s1 = $spreadsheet->getActiveSheet();
        $s1->setTitle('Resumen ejecutivo');
        self::populateExecutiveSummarySheet($s1, $dataset, 'NÓMINA Y ASISTENCIA — REPORTE CORPORATIVO (NO MONETARIO)', true);

        $s2 = $spreadsheet->createSheet();
        $s2->setTitle('Personal');
        self::populateCorporatePayrollPersonnelSheet($s2, $dataset);

        $s3 = $spreadsheet->createSheet();
        $s3->setTitle('Detalle diario');
        self::populateCorporateDailySheet($s3, $dataset, true);

        $s4 = $spreadsheet->createSheet();
        $s4->setTitle('Incidencias');
        self::populateCorporateIncidencesSheet($s4, $dataset);

        $spreadsheet->setActiveSheetIndex(0);
        return $spreadsheet;
    }

    /**
     * NOM-01 Technical Payroll Workbook (preserves full 29-column breakdown + Trazabilidad — §7).
     *
     * @param array<string,mixed> $dataset
     */
    public static function buildTechnicalPayrollWorkbook(array $dataset): Spreadsheet
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getProperties()
            ->setCreator('ADMON GAS — Portal3')
            ->setTitle('Consolidado técnico de Nómina y asistencia (NOM-01)')
            ->setSubject('Detalle técnico no monetario de asistencia y referencias de nómina');

        $s1 = $spreadsheet->getActiveSheet();
        $s1->setTitle('Consolidado Nómina');
        self::populateTechnicalPayrollSummarySheet($s1, $dataset);

        $s2 = $spreadsheet->createSheet();
        $s2->setTitle('Detalle diario');
        self::populateTechnicalDailySheet($s2, $dataset, true);

        $s3 = $spreadsheet->createSheet();
        $s3->setTitle('Incidencias y pendientes');
        self::populateTechnicalIncidencesSheet($s3, $dataset);

        $s4 = $spreadsheet->createSheet();
        $s4->setTitle('Trazabilidad');
        self::populateTraceabilitySheet($s4, $dataset, 'Consolidado técnico de Nómina y asistencia (NOM-01 · no monetario)');

        $spreadsheet->setActiveSheetIndex(0);
        return $spreadsheet;
    }

    /** Render Spreadsheet to binary XLSX bytes in memory. */
    public static function toBinary(Spreadsheet $spreadsheet): string
    {
        $writer = new Xlsx($spreadsheet);
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open temporary XLSX stream.');
        }
        $writer->save($stream);
        rewind($stream);
        $bytes = stream_get_contents($stream);
        fclose($stream);
        return is_string($bytes) ? $bytes : '';
    }

    // -----------------------------------------------------------------------
    // CORPORATE SHEETS (§5, §7, §8)
    // -----------------------------------------------------------------------

    /** @param array<string,mixed> $dataset */
    private static function populateExecutiveSummarySheet(Worksheet $sheet, array $dataset, string $title, bool $isPayroll): void
    {
        $t = is_array($dataset['traceability'] ?? null) ? $dataset['traceability'] : [];
        $counts = is_array($dataset['counts'] ?? null) ? $dataset['counts'] : [];
        $gt = is_array($dataset['grand_totals'] ?? null) ? $dataset['grand_totals'] : [];
        $fmt = is_array($gt['formatted'] ?? null) ? $gt['formatted'] : [];
        $period = is_array($dataset['period'] ?? null) ? $dataset['period'] : [];

        // Header banner
        $sheet->mergeCells('A1:D1');
        $sheet->setCellValueExplicit('A1', ChecadorDurationFormatter::sanitizeSpreadsheetText('ADMON GAS · ' . $title), DataType::TYPE_STRING);
        $sheet->getStyle('A1:D1')->applyFromArray([
            'font' => ['bold' => true, 'size' => 14, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_PRIMARY_BG]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_LEFT],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(30);

        $sheet->mergeCells('A2:D2');
        $sheet->setCellValueExplicit('A2', ChecadorDurationFormatter::sanitizeSpreadsheetText('Portal3 · Control de Asistencia — Consulta informativa de solo lectura'), DataType::TYPE_STRING);
        $sheet->getStyle('A2:D2')->applyFromArray([
            'font' => ['italic' => true, 'size' => 9.5, 'color' => ['rgb' => '2C3E50']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_BANNER_BG]],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(18);

        $row = 4;
        $row = self::writeExecSectionHeader($sheet, $row, '1. IDENTIFICACIÓN DEL REPORTE');
        $scopeLabel = (string) ($dataset['export_scope']['label'] ?? ($gt['scope_summary'] ?? 'Todo el personal autorizado'));
        $mc = is_array($gt['metric_completeness'] ?? null) ? $gt['metric_completeness'] : [];
        $schedMc = is_array($mc['scheduled_seconds'] ?? null) ? $mc['scheduled_seconds'] : null;
        $workedMc = is_array($mc['worked_seconds'] ?? null) ? $mc['worked_seconds'] : null;
        $restMc = is_array($mc['rest_credited_seconds'] ?? null) ? $mc['rest_credited_seconds'] : null;
        $outMc = is_array($mc['outside_schedule_seconds'] ?? null) ? $mc['outside_schedule_seconds'] : null;

        $identRows = [
            ['Estación', (string) ($dataset['workplace']['nombre'] ?? 'Estación autorizada'), 'Fecha de emisión', (string) ($t['generated_at_local'] ?? '')],
            ['Periodo consultado', (string) ($period['label'] ?? ''), 'Emitido por', (string) ($t['authorized_user'] ?? '')],
            ['Alcance del archivo', $scopeLabel, 'Zona horaria', (string) ($t['timezone'] ?? 'America/Mexico_City')],
            ['Estado del periodo', (string) ($period['period_state_label'] ?? ''), 'Periodicidad de nómina', (string) ($period['payroll_periodicity_label'] ?? '')],
        ];
        foreach ($identRows as $ir) {
            self::setText($sheet, 1, $row, $ir[0]);
            self::setText($sheet, 2, $row, $ir[1]);
            self::setText($sheet, 3, $row, $ir[2]);
            self::setText($sheet, 4, $row, $ir[3]);
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $sheet->getStyle("C{$row}")->getFont()->setBold(true);
            $sheet->getStyle("A{$row}:D{$row}")->getBorders()->getAllBorders()->applyFromArray([
                'borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER],
            ]);
            $row++;
        }

        $row++;
        $row = self::writeExecSectionHeader($sheet, $row, '2. INDICADORES GENERALES DEL PERIODO (COMPLETITUD POR MÉTRICA)');
        $schedValueText = $schedMc !== null
            ? ($schedMc['label'] . ' (' . $schedMc['detail'] . ')')
            : (string) ($fmt['scheduled_hours'] ?? 'No determinado');
        $workedValueText = $workedMc !== null
            ? ($workedMc['label'] . ' (' . $workedMc['detail'] . ')')
            : (string) ($fmt['worked_hours'] ?? 'No determinado');
        $restValueText = $restMc !== null
            ? ($restMc['label'] . ' (' . $restMc['detail'] . ')')
            : (string) ($fmt['rest_credited_hours'] ?? 'No determinado');
        $outValueText = $outMc !== null
            ? ($outMc['label'] . ' (' . $outMc['detail'] . ')')
            : (string) ($fmt['outside_schedule_hours'] ?? 'No determinado');

        $kpis = [
            ['Personal incluido', (int) ($counts['workers'] ?? 0), 'Personal con asistencia completa', (int) ($counts['workers_complete'] ?? 0)],
            ['Personal pendiente o sin información', (int) ($counts['workers_pending_or_undetermined'] ?? 0), 'Días trabajados acreditados', (string) ($gt['worked_days_accredited_display'] ?? 'N/D')],
            ['Programación de horas', $schedValueText, 'Asistencia evaluada (HH:mm)', $workedValueText],
            ['Descansos acreditados', $restValueText, 'Horas fuera de horario (cand.)', $outValueText],
            ['Faltas acreditadas', (int) ($gt['credited_absences'] ?? 0), 'Incidencias pendientes', (int) ($counts['pending_incidences'] ?? 0)],
        ];
        if ($isPayroll) {
            $kpis[] = ['Horas trabajadas (decimal)', (string) ($fmt['worked_decimal'] ?? 'No determinado'), 'Vacaciones / Permisos / Incapacidades', sprintf('%d / %d / %d', (int) ($gt['vacations'] ?? 0), (int) ($gt['permissions'] ?? 0), (int) ($gt['disabilities'] ?? 0))];
        }
        foreach ($kpis as $idx => $kp) {
            self::setText($sheet, 1, $row, $kp[0]);
            is_int($kp[1]) ? self::setInt($sheet, 2, $row, $kp[1]) : self::setText($sheet, 2, $row, $kp[1]);
            self::setText($sheet, 3, $row, $kp[2]);
            is_int($kp[3]) ? self::setInt($sheet, 4, $row, $kp[3]) : self::setText($sheet, 4, $row, $kp[3]);
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $sheet->getStyle("C{$row}")->getFont()->setBold(true);
            $sheet->getStyle("B{$row}")->getAlignment()->setWrapText(true);
            $sheet->getStyle("D{$row}")->getAlignment()->setWrapText(true);
            if ($idx % 2 === 1) {
                self::tintRow($sheet, $row, 4, self::COLOR_ZEBRA_BG);
            }
            $sheet->getStyle("A{$row}:D{$row}")->getBorders()->getAllBorders()->applyFromArray([
                'borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::COLOR_BORDER],
            ]);
            $row++;
        }

        $row++;
        $row = self::writeExecSectionHeader($sheet, $row, '3. SITUACIONES QUE REQUIEREN ATENCIÓN');
        $alerts = [];
        if (((int) ($counts['unique_journeys'] ?? 0)) === 0) {
            $alerts[] = 'Información de asistencia aún no disponible para esta estación y periodo. Cero faltas acreditadas no equivale a asistencia completa.';
        }
        if ($schedMc !== null && $schedMc['state'] === 'partial') {
            $alerts[] = $schedMc['label'] . ' (' . $schedMc['detail'] . '): ' . $schedMc['undetermined_count'] . ' colaborador(es) sin horario programado determinado.';
        }
        if (((int) ($counts['incomplete_journeys'] ?? 0)) > 0) {
            $alerts[] = (int) $counts['incomplete_journeys'] . ' jornada(s) incompleta(s) o pendiente(s) de sincronización; los totales de asistencia se presentan como parciales.';
        }
        if (((int) ($counts['pending_incidences'] ?? 0)) > 0) {
            $alerts[] = (int) $counts['pending_incidences'] . ' incidencia(s) pendiente(s) de autorización o resolución administrativa.';
        }
        if (((int) ($gt['qa_records_observed'] ?? 0)) > 0) {
            $alerts[] = 'Nota de entorno local: el catálogo incluye ' . (int) $gt['qa_records_observed'] . ' registro(s) de prueba/QA (conservados sin exclusión por nombre); las cifras locales no constituyen resultados operativos definitivos.';
        }
        if ($alerts === []) {
            $alerts[] = 'Sin alertas operativas pendientes detectadas en las revisiones efectivas del periodo.';
        }
        foreach ($alerts as $al) {
            $sheet->mergeCells("A{$row}:D{$row}");
            self::setText($sheet, 1, $row, '• ' . $al);
            $sheet->getStyle("A{$row}:D{$row}")->getAlignment()->setWrapText(true);
            if (((int) ($counts['unique_journeys'] ?? 0)) === 0 || ((int) ($counts['incomplete_journeys'] ?? 0)) > 0 || ((int) ($counts['pending_incidences'] ?? 0)) > 0) {
                self::tintRow($sheet, $row, 4, self::COLOR_WARN_BG);
            }
            $sheet->getRowDimension($row)->setRowHeight(24);
            $row++;
        }

        $row++;
        $row = self::writeExecSectionHeader($sheet, $row, '4. LIMITACIONES RELEVANTES Y CRITERIOS');
        $notes = [
            'Unidad de cálculo: segundos enteros persistidos; duración Excel numérica ([h]:mm) sin falsos ceros cuando falta cálculo ("No determinado").',
            'Horas fuera de horario (candidatas) NO equivalen a tiempo extraordinario autorizado ni pagable.',
            'Descansos acreditados se muestran únicamente cuando existen segmentos de descanso calculados; los descansos computables como trabajo (LFT Art. 64) permanecen como No determinado.',
            $isPayroll
                ? 'Documento de apoyo no monetario para preparación de nómina: no calcula salarios, deducciones, sanciones ni timbrado CFDI.'
                : 'Reporte operativo de solo lectura: no sustituye dictámenes jurídicos ni certifica cumplimiento legal integral.',
        ];
        foreach ($notes as $n) {
            $sheet->mergeCells("A{$row}:D{$row}");
            self::setText($sheet, 1, $row, '— ' . $n);
            $sheet->getStyle("A{$row}:D{$row}")->getAlignment()->setWrapText(true);
            $sheet->getStyle("A{$row}:D{$row}")->getFont()->setSize(9);
            $sheet->getRowDimension($row)->setRowHeight(22);
            $row++;
        }

        $sheet->getColumnDimension('A')->setWidth(34);
        $sheet->getColumnDimension('B')->setWidth(36);
        $sheet->getColumnDimension('C')->setWidth(34);
        $sheet->getColumnDimension('D')->setWidth(36);

        // Configure single-page corporate print setup (§8)
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setFitToWidth(1)
            ->setFitToHeight(1);
        $sheet->setShowGridlines(true);
    }

    private static function writeExecSectionHeader(Worksheet $sheet, int $row, string $label): int
    {
        $sheet->mergeCells("A{$row}:D{$row}");
        $sheet->setCellValueExplicit("A{$row}", ChecadorDurationFormatter::sanitizeSpreadsheetText($label), DataType::TYPE_STRING);
        $sheet->getStyle("A{$row}:D{$row}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_SECONDARY_BG]],
        ]);
        $sheet->getRowDimension($row)->setRowHeight(20);
        return $row + 1;
    }

    /** Sheet 2 of Corporate REP-01: Personal (14 concise RH columns — §5). @param array<string,mixed> $dataset */
    private static function populateCorporatePersonnelSheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Número de colaborador',
            'Nombre',
            'Puesto',
            'Días trabajados acreditados',
            'Descansos programados',
            'Faltas acreditadas',
            'Horas programadas',
            'Horas trabajadas',
            'Descanso acreditado',
            'Retardo',
            'Salida anticipada',
            'Horas fuera de horario',
            'Incidencias pendientes',
            'Estado',
        ];
        $headerRow = self::writeBannerAndHeader($sheet, 'PERSONAL — RESUMEN CORPORATIVO EN HORAS', $dataset, $headers);
        $rowIdx = $headerRow + 1;
        $firstDataRow = $rowIdx;

        foreach (is_array($dataset['summary_rows'] ?? null) ? $dataset['summary_rows'] : [] as $r) {
            self::setText($sheet, 1, $rowIdx, $r['employee_number'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 3, $rowIdx, $r['position_name'] ?? '');
            if (!empty($r['has_attendance_evidence'])) {
                self::setInt($sheet, 4, $rowIdx, (int) ($r['worked_days'] ?? 0));
            } else {
                self::setText($sheet, 4, $rowIdx, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
            }
            self::setInt($sheet, 5, $rowIdx, (int) ($r['rest_days'] ?? 0));
            self::setInt($sheet, 6, $rowIdx, (int) ($r['credited_absences'] ?? 0));
            self::setDuration($sheet, 7, $rowIdx, $r['scheduled_seconds'] ?? null);
            self::setDuration($sheet, 8, $rowIdx, $r['worked_seconds'] ?? null);
            self::setDuration($sheet, 9, $rowIdx, $r['rest_credited_seconds'] ?? null);
            self::setDuration($sheet, 10, $rowIdx, $r['tardiness_seconds'] ?? null);
            self::setDuration($sheet, 11, $rowIdx, $r['early_departure_seconds'] ?? null);
            self::setDuration($sheet, 12, $rowIdx, $r['outside_schedule_seconds'] ?? null);
            self::setInt($sheet, 13, $rowIdx, (int) ($r['pending_incidences'] ?? 0));
            self::setText($sheet, 14, $rowIdx, $r['completeness_status'] ?? '');

            if (((int) ($r['incomplete_journeys'] ?? 0)) > 0 || ((int) ($r['pending_incidences'] ?? 0)) > 0) {
                self::tintRow($sheet, $rowIdx, count($headers), self::COLOR_WARN_BG);
            }
            $rowIdx++;
        }

        $lastDataRow = $rowIdx - 1;
        $totalRow = $rowIdx;
        $gt = is_array($dataset['grand_totals'] ?? null) ? $dataset['grand_totals'] : [];
        self::setText($sheet, 1, $totalRow, self::totalsRowPrefix($gt));
        if ($lastDataRow >= $firstDataRow) {
            foreach ([4, 5, 6, 13] as $intCol) {
                self::setSafeIntSum($sheet, $intCol, $totalRow, $firstDataRow, $lastDataRow);
            }
            foreach ([7, 8, 9, 10, 11, 12] as $durCol) {
                self::setSafeDurationSum($sheet, $durCol, $totalRow, $firstDataRow, $lastDataRow);
            }
        }
        self::setText($sheet, 14, $totalRow, self::perMetricTotalsSummary($gt));
        self::styleTotalsRow($sheet, $totalRow, count($headers));
        self::finalizeTableSheet($sheet, $headerRow, $totalRow, count($headers), true, max($headerRow, $lastDataRow));
    }

    /** Sheet 2 of Corporate NOM-01: Personal (16 payroll columns, selective decimal hours — §7). @param array<string,mixed> $dataset */
    private static function populateCorporatePayrollPersonnelSheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Número de colaborador',
            'Nombre',
            'Puesto',
            'Días trabajados acreditados',
            'Descansos programados',
            'Faltas acreditadas',
            'Vacaciones',
            'Permisos',
            'Incapacidades',
            'Horas programadas',
            'Horas trabajadas',
            'Horas trabajadas (decimal)',
            'Retardos',
            'Salidas anticipadas',
            'Fuera de horario cand.',
            'Fuera de horario (decimal)',
            'Horas extra reconocidas',
            'Incidencias pendientes',
            'Estado de completitud',
        ];
        $headerRow = self::writeBannerAndHeader($sheet, 'PERSONAL — CONSOLIDADO CORPORATIVO PARA NÓMINA (NO MONETARIO)', $dataset, $headers);
        $rowIdx = $headerRow + 1;
        $firstDataRow = $rowIdx;

        foreach (is_array($dataset['summary_rows'] ?? null) ? $dataset['summary_rows'] : [] as $r) {
            self::setText($sheet, 1, $rowIdx, $r['employee_number'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 3, $rowIdx, $r['position_name'] ?? '');
            if (!empty($r['has_attendance_evidence'])) {
                self::setInt($sheet, 4, $rowIdx, (int) ($r['worked_days'] ?? 0));
            } else {
                self::setText($sheet, 4, $rowIdx, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
            }
            self::setInt($sheet, 5, $rowIdx, (int) ($r['rest_days'] ?? 0));
            self::setInt($sheet, 6, $rowIdx, (int) ($r['credited_absences'] ?? 0));
            self::setInt($sheet, 7, $rowIdx, (int) ($r['vacations'] ?? 0));
            self::setInt($sheet, 8, $rowIdx, (int) ($r['permissions'] ?? 0));
            self::setInt($sheet, 9, $rowIdx, (int) ($r['disabilities'] ?? 0));
            self::setDuration($sheet, 10, $rowIdx, $r['scheduled_seconds'] ?? null);
            self::setDuration($sheet, 11, $rowIdx, $r['worked_seconds'] ?? null);
            self::setDecimalHours($sheet, 12, $rowIdx, $r['worked_seconds'] ?? null);
            self::setDuration($sheet, 13, $rowIdx, $r['tardiness_seconds'] ?? null);
            self::setDuration($sheet, 14, $rowIdx, $r['early_departure_seconds'] ?? null);
            self::setDuration($sheet, 15, $rowIdx, $r['outside_schedule_seconds'] ?? null);
            self::setDecimalHours($sheet, 16, $rowIdx, $r['outside_schedule_seconds'] ?? null);
            self::setDuration($sheet, 17, $rowIdx, $r['extraordinary_recognized_seconds'] ?? null);
            self::setInt($sheet, 18, $rowIdx, (int) ($r['pending_incidences'] ?? 0));
            self::setText($sheet, 19, $rowIdx, $r['completeness_status'] ?? '');

            if (((int) ($r['incomplete_journeys'] ?? 0)) > 0 || ((int) ($r['pending_incidences'] ?? 0)) > 0) {
                self::tintRow($sheet, $rowIdx, count($headers), self::COLOR_WARN_BG);
            }
            $rowIdx++;
        }

        $lastDataRow = $rowIdx - 1;
        $totalRow = $rowIdx;
        $gt = is_array($dataset['grand_totals'] ?? null) ? $dataset['grand_totals'] : [];
        self::setText($sheet, 1, $totalRow, self::totalsRowPrefix($gt));
        if ($lastDataRow >= $firstDataRow) {
            foreach ([4, 5, 6, 7, 8, 9, 18] as $intCol) {
                self::setSafeIntSum($sheet, $intCol, $totalRow, $firstDataRow, $lastDataRow);
            }
            foreach ([10, 11, 13, 14, 15, 17] as $durCol) {
                self::setSafeDurationSum($sheet, $durCol, $totalRow, $firstDataRow, $lastDataRow);
            }
            foreach ([12, 16] as $decCol) {
                self::setSafeDecimalSum($sheet, $decCol, $totalRow, $firstDataRow, $lastDataRow);
            }
        }
        self::setText($sheet, 19, $totalRow, self::perMetricTotalsSummary($gt));
        self::styleTotalsRow($sheet, $totalRow, count($headers));
        self::finalizeTableSheet($sheet, $headerRow, $totalRow, count($headers), true, max($headerRow, $lastDataRow));
    }

    /** Sheet 3 of Corporate REP-01 & NOM-01: Detalle diario (§5, §7). @param array<string,mixed> $dataset */
    private static function populateCorporateDailySheet(Worksheet $sheet, array $dataset, bool $includeDecimal): void
    {
        $headers = [
            'Colaborador',
            'Fecha laboral',
            'Turno',
            'Entrada',
            'Salida',
        ];
        if ($includeDecimal) {
            $headers[] = 'Horas programadas';
        }
        $headers[] = 'Horas trabajadas';
        if ($includeDecimal) {
            $headers[] = 'Horas trabajadas (decimal)';
        } else {
            $headers[] = 'Descanso';
        }
        $headers[] = 'Incidencia';
        $headers[] = 'Estado';

        $headerRow = self::writeBannerAndHeader($sheet, 'DETALLE DIARIO — REVISIONES EFECTIVAS', $dataset, $headers);
        $rowIdx = $headerRow + 1;
        $firstDataRow = $rowIdx;

        foreach (is_array($dataset['daily_rows'] ?? null) ? $dataset['daily_rows'] : [] as $r) {
            $col = 1;
            self::setText($sheet, $col++, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['labor_date'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['shift_name'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['recorded_entry_local'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['recorded_exit_local'] ?? '');
            if ($includeDecimal) {
                self::setDuration($sheet, $col++, $rowIdx, $r['scheduled_seconds'] ?? null);
            }
            self::setDuration($sheet, $col++, $rowIdx, $r['worked_seconds'] ?? null);
            if ($includeDecimal) {
                self::setDecimalHours($sheet, $col++, $rowIdx, $r['worked_seconds'] ?? null);
            } else {
                if (!empty($r['rest_is_credited'])) {
                    self::setDuration($sheet, $col++, $rowIdx, $r['rest_seconds'] ?? null);
                } else {
                    self::setText($sheet, $col++, $rowIdx, $r['rest_hours'] ?? ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
                }
            }
            self::setText($sheet, $col++, $rowIdx, $r['incidences_text'] ?? '');
            self::setText($sheet, $col++, $rowIdx, ($r['journey_status'] ?? '') . ' · ' . ($r['result_nature'] ?? ''));

            if (!empty($r['is_incomplete']) || empty($r['is_definitive'])) {
                self::tintRow($sheet, $rowIdx, count($headers), self::COLOR_WARN_BG);
            }
            $rowIdx++;
        }

        $lastDataRow = $rowIdx - 1;
        $totalRow = $rowIdx;
        self::setText($sheet, 1, $totalRow, 'TOTALES DISPONIBLES');
        if ($lastDataRow >= $firstDataRow) {
            if ($includeDecimal) {
                self::setSafeDurationSum($sheet, 6, $totalRow, $firstDataRow, $lastDataRow);
                self::setSafeDurationSum($sheet, 7, $totalRow, $firstDataRow, $lastDataRow);
                self::setSafeDecimalSum($sheet, 8, $totalRow, $firstDataRow, $lastDataRow);
            } else {
                self::setSafeDurationSum($sheet, 6, $totalRow, $firstDataRow, $lastDataRow);
                self::setSafeDurationSum($sheet, 7, $totalRow, $firstDataRow, $lastDataRow);
            }
        } else {
            self::setText($sheet, 2, $totalRow, 'Sin información de asistencia ni programación en el periodo.');
            self::setText($sheet, 6, $totalRow, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
        }
        self::styleTotalsRow($sheet, $totalRow, count($headers));
        self::finalizeTableSheet($sheet, $headerRow, $totalRow, count($headers), true, max($headerRow, $lastDataRow));
    }

    /** Sheet 4 of Corporate REP-01 & NOM-01: Incidencias (original period + overlap dates — §6). @param array<string,mixed> $dataset */
    private static function populateCorporateIncidencesSheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Colaborador',
            'Periodo original de incidencia',
            'Fechas en el periodo consultado',
            'Tipo',
            'Estado',
            'Responsable autorizado',
            'Efecto administrativo',
        ];
        $headerRow = self::writeBannerAndHeader($sheet, 'INCIDENCIAS ADMINISTRATIVAS — REVISIONES EFECTIVAS', $dataset, $headers);
        $rowIdx = $headerRow + 1;

        $rows = is_array($dataset['incidences_rows'] ?? null) ? $dataset['incidences_rows'] : [];
        foreach ($rows as $r) {
            self::setText($sheet, 1, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['original_date_range'] ?? ($r['date_range'] ?? ''));
            $overlapText = (string) ($r['overlap_date_range'] ?? ($r['date_range'] ?? ''));
            if (!empty($r['crosses_period_boundary'])) {
                $overlapText .= ' (' . (int) ($r['overlap_days_count'] ?? 0) . ' día(s) coincidentes)';
            }
            self::setText($sheet, 3, $rowIdx, $overlapText);
            self::setText($sheet, 4, $rowIdx, $r['type_label'] ?? '');
            self::setText($sheet, 5, $rowIdx, $r['status_label'] ?? '');
            self::setText($sheet, 6, $rowIdx, $r['responsible_name'] ?? '');
            self::setText($sheet, 7, $rowIdx, $r['journey_effect'] ?? '');
            if (!empty($r['is_pending'])) {
                self::tintRow($sheet, $rowIdx, count($headers), self::COLOR_WARN_BG);
            }
            $rowIdx++;
        }
        if ($rows === []) {
            self::setText($sheet, 1, $rowIdx, 'Sin incidencias registradas en el periodo.');
            $rowIdx++;
        }

        self::finalizeTableSheet($sheet, $headerRow, $rowIdx - 1, count($headers));
    }

    /** Sheet 5 of Corporate REP-01: Marcaciones (5 clean columns — §5). @param array<string,mixed> $dataset */
    private static function populateCorporatePunchesSheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Colaborador',
            'Estación',
            'Fecha y hora local',
            'Método',
            'Clasificación y estado',
        ];
        $headerRow = self::writeBannerAndHeader($sheet, 'MARCACIONES ORIGINALES DEL PERIODO (FECHA LOCAL DE CAPTURA)', $dataset, $headers);
        $rowIdx = $headerRow + 1;

        $rows = is_array($dataset['raw_punches_rows'] ?? null) ? $dataset['raw_punches_rows'] : [];
        foreach ($rows as $r) {
            self::setText($sheet, 1, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['station_name'] ?? '');
            self::setText($sheet, 3, $rowIdx, $r['occurred_local'] ?? '');
            self::setText($sheet, 4, $rowIdx, $r['capture_method_label'] ?? '');
            $status = (string) ($r['processing_status_label'] ?? '');
            $ld = (string) ($r['credited_labor_date'] ?? 'No acreditada');
            self::setText($sheet, 5, $rowIdx, $status . ' · Fecha laboral: ' . $ld);
            $rowIdx++;
        }
        if ($rows === []) {
            self::setText($sheet, 1, $rowIdx, 'Sin marcaciones originales registradas en el periodo consultado.');
            $rowIdx++;
        }

        self::finalizeTableSheet($sheet, $headerRow, $rowIdx - 1, count($headers));
    }

    // -----------------------------------------------------------------------
    // TECHNICAL SHEETS (Preserved 7-sheet REP-01 & Detailed NOM-01 with fixed anti-false-zero totals!)
    // -----------------------------------------------------------------------

    /** @param array<string,mixed> $dataset */
    private static function populateTechnicalSummarySheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Número de colaborador', 'Nombre', 'Puesto', 'Estación de adscripción', 'Estación donde trabajó',
            'Días programados', 'Días trabajados', 'Días de descanso', 'Faltas acreditadas', 'Vacaciones',
            'Permisos', 'Incapacidades', 'Jornadas incompletas', 'Horas programadas', 'Horas efectivamente trabajadas',
            'Horas de descanso programadas', 'Horas de descanso acreditadas', 'Horas de descanso computables como trabajo',
            'Tiempo de retardo', 'Tiempo de salida anticipada', 'Horas fuera de horario', 'Horas extraordinarias candidatas',
            'Horas extraordinarias reconocidas', 'Horas trabajadas en domingo', 'Horas trabajadas en descanso semanal',
            'Horas trabajadas en festivos', 'Diferencia respecto al horario programado', 'Incidencias pendientes', 'Estado de completitud',
        ];

        $headerRow = self::writeBannerAndHeader($sheet, 'RESUMEN GENERAL TÉCNICO DE ASISTENCIA EN HORAS (REP-01)', $dataset, $headers);
        $rowIdx = $headerRow + 1;
        $firstDataRow = $rowIdx;

        foreach (is_array($dataset['summary_rows'] ?? null) ? $dataset['summary_rows'] : [] as $r) {
            self::setText($sheet, 1, $rowIdx, $r['employee_number'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 3, $rowIdx, $r['position_name'] ?? '');
            self::setText($sheet, 4, $rowIdx, $r['adscription_station'] ?? '');
            self::setText($sheet, 5, $rowIdx, $r['worked_station'] ?? '');
            self::setInt($sheet, 6, $rowIdx, (int) ($r['scheduled_days'] ?? 0));
            self::setInt($sheet, 7, $rowIdx, (int) ($r['worked_days'] ?? 0));
            self::setInt($sheet, 8, $rowIdx, (int) ($r['rest_days'] ?? 0));
            self::setInt($sheet, 9, $rowIdx, (int) ($r['credited_absences'] ?? 0));
            self::setInt($sheet, 10, $rowIdx, (int) ($r['vacations'] ?? 0));
            self::setInt($sheet, 11, $rowIdx, (int) ($r['permissions'] ?? 0));
            self::setInt($sheet, 12, $rowIdx, (int) ($r['disabilities'] ?? 0));
            self::setInt($sheet, 13, $rowIdx, (int) ($r['incomplete_journeys'] ?? 0));
            self::setDuration($sheet, 14, $rowIdx, $r['scheduled_seconds'] ?? null);
            self::setDuration($sheet, 15, $rowIdx, $r['worked_seconds'] ?? null);
            self::setDuration($sheet, 16, $rowIdx, $r['rest_scheduled_seconds'] ?? null);
            self::setDuration($sheet, 17, $rowIdx, $r['rest_credited_seconds'] ?? null);
            self::setDuration($sheet, 18, $rowIdx, $r['rest_computable_as_work_seconds'] ?? null);
            self::setDuration($sheet, 19, $rowIdx, $r['tardiness_seconds'] ?? null);
            self::setDuration($sheet, 20, $rowIdx, $r['early_departure_seconds'] ?? null);
            self::setDuration($sheet, 21, $rowIdx, $r['outside_schedule_seconds'] ?? null);
            self::setDuration($sheet, 22, $rowIdx, $r['extraordinary_candidate_seconds'] ?? null);
            self::setDuration($sheet, 23, $rowIdx, $r['extraordinary_recognized_seconds'] ?? null);
            self::setDuration($sheet, 24, $rowIdx, $r['sunday_worked_seconds'] ?? null);
            self::setDuration($sheet, 25, $rowIdx, $r['weekly_rest_worked_seconds'] ?? null);
            self::setDuration($sheet, 26, $rowIdx, $r['holiday_worked_seconds'] ?? null);
            self::setDuration($sheet, 27, $rowIdx, $r['delta_seconds'] ?? null);
            self::setInt($sheet, 28, $rowIdx, (int) ($r['pending_incidences'] ?? 0));
            self::setText($sheet, 29, $rowIdx, $r['completeness_status'] ?? '');

            if (((int) ($r['incomplete_journeys'] ?? 0)) > 0 || ((int) ($r['pending_incidences'] ?? 0)) > 0) {
                self::tintRow($sheet, $rowIdx, count($headers), self::COLOR_WARN_BG);
            }
            $rowIdx++;
        }

        $lastDataRow = $rowIdx - 1;
        $totalRow = $rowIdx;
        $gt = is_array($dataset['grand_totals'] ?? null) ? $dataset['grand_totals'] : [];
        self::setText($sheet, 1, $totalRow, self::totalsRowPrefix($gt));
        if ($lastDataRow >= $firstDataRow) {
            foreach ([6, 7, 8, 9, 10, 11, 12, 13, 28] as $intCol) {
                self::setSafeIntSum($sheet, $intCol, $totalRow, $firstDataRow, $lastDataRow);
            }
            foreach ([14, 15, 16, 17, 19, 20, 21, 22, 24, 25, 26, 27] as $durCol) {
                self::setSafeDurationSum($sheet, $durCol, $totalRow, $firstDataRow, $lastDataRow);
            }
            self::setText($sheet, 18, $totalRow, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
            self::setText($sheet, 23, $totalRow, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
        } else {
            self::setText($sheet, 2, $totalRow, 'Sin colaboradores con registros en el periodo.');
        }
        self::setText($sheet, 29, $totalRow, self::perMetricTotalsSummary($gt));

        self::styleTotalsRow($sheet, $totalRow, count($headers));
        self::finalizeTableSheet($sheet, $headerRow, $totalRow, count($headers), true, max($headerRow, $lastDataRow));
    }

    /** @param array<string,mixed> $dataset */
    private static function populateTechnicalDailySheet(Worksheet $sheet, array $dataset, bool $includeDecimal = false): void
    {
        $headers = [
            'Colaborador', 'Fecha laboral acreditada', 'Día de la semana', 'Turno programado',
            'Entrada programada', 'Salida programada', 'Entrada registrada', 'Salida registrada',
            'Horas programadas', 'Horas trabajadas',
        ];
        if ($includeDecimal) {
            $headers[] = 'Horas trabajadas (decimal)';
        }
        $headers = array_merge($headers, [
            'Horas de descanso', 'Tiempo de retardo', 'Tiempo de salida anticipada',
            'Horas fuera de horario', 'Incidencias', 'Estado de jornada', 'Resultado (Provisional / Definitivo)',
        ]);

        $headerRow = self::writeBannerAndHeader($sheet, 'ASISTENCIA DIARIA — REVISIONES EFECTIVAS', $dataset, $headers);
        $rowIdx = $headerRow + 1;
        $firstDataRow = $rowIdx;

        foreach (is_array($dataset['daily_rows'] ?? null) ? $dataset['daily_rows'] : [] as $r) {
            $col = 1;
            self::setText($sheet, $col++, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['labor_date'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['weekday'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['shift_name'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['scheduled_start_local'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['scheduled_end_local'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['recorded_entry_local'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['recorded_exit_local'] ?? '');
            self::setDuration($sheet, $col++, $rowIdx, $r['scheduled_seconds'] ?? null);
            self::setDuration($sheet, $col++, $rowIdx, $r['worked_seconds'] ?? null);
            if ($includeDecimal) {
                self::setDecimalHours($sheet, $col++, $rowIdx, $r['worked_seconds'] ?? null);
            }
            if (!empty($r['rest_is_credited'])) {
                self::setDuration($sheet, $col++, $rowIdx, $r['rest_seconds'] ?? null);
            } else {
                self::setText($sheet, $col++, $rowIdx, $r['rest_hours'] ?? ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
            }
            self::setDuration($sheet, $col++, $rowIdx, $r['tardiness_seconds'] ?? null);
            self::setDuration($sheet, $col++, $rowIdx, $r['early_departure_seconds'] ?? null);
            self::setDuration($sheet, $col++, $rowIdx, $r['outside_schedule_seconds'] ?? null);
            self::setText($sheet, $col++, $rowIdx, $r['incidences_text'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['journey_status'] ?? '');
            self::setText($sheet, $col++, $rowIdx, $r['result_nature'] ?? '');

            if (!empty($r['is_incomplete']) || empty($r['is_definitive'])) {
                self::tintRow($sheet, $rowIdx, count($headers), self::COLOR_WARN_BG);
            }
            $rowIdx++;
        }

        $lastDataRow = $rowIdx - 1;
        $totalRow = $rowIdx;
        self::setText($sheet, 1, $totalRow, 'TOTALES');
        if ($lastDataRow >= $firstDataRow) {
            $durCols = $includeDecimal ? [9, 10, 13, 14, 15] : [9, 10, 12, 13, 14];
            foreach ($durCols as $cIdx) {
                self::setSafeDurationSum($sheet, $cIdx, $totalRow, $firstDataRow, $lastDataRow);
            }
            if ($includeDecimal) {
                self::setSafeDecimalSum($sheet, 11, $totalRow, $firstDataRow, $lastDataRow);
            }
        } else {
            self::setText($sheet, 9, $totalRow, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
            self::setText($sheet, 10, $totalRow, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
        }
        self::styleTotalsRow($sheet, $totalRow, count($headers));
        self::finalizeTableSheet($sheet, $headerRow, $totalRow, count($headers), true, max($headerRow, $lastDataRow));
    }

    /** @param array<string,mixed> $dataset */
    private static function populateRawPunchesSheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Colaborador', 'Estación', 'Fecha y hora local', 'Fecha y hora UTC', 'Dispositivo',
            'Método de captura', 'UUID', 'Fecha de recepción (local)', 'Fecha laboral acreditada', 'Estado de procesamiento',
        ];
        $headerRow = self::writeBannerAndHeader($sheet, 'MARCACIONES ORIGINALES (INMUTABLES · SIN DATOS BIOMÉTRICOS NI SECRETOS)', $dataset, $headers);
        $rowIdx = $headerRow + 1;

        foreach (is_array($dataset['raw_punches_rows'] ?? null) ? $dataset['raw_punches_rows'] : [] as $r) {
            self::setText($sheet, 1, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['station_name'] ?? '');
            self::setText($sheet, 3, $rowIdx, $r['occurred_local'] ?? '');
            self::setText($sheet, 4, $rowIdx, $r['occurred_utc'] ?? '');
            self::setText($sheet, 5, $rowIdx, $r['device_name'] ?? '');
            self::setText($sheet, 6, $rowIdx, $r['capture_method_label'] ?? '');
            self::setText($sheet, 7, $rowIdx, $r['event_uuid'] ?? '');
            self::setText($sheet, 8, $rowIdx, $r['received_local'] ?? '');
            self::setText($sheet, 9, $rowIdx, $r['credited_labor_date'] ?? 'No acreditada');
            self::setText($sheet, 10, $rowIdx, $r['processing_status_label'] ?? '');
            $rowIdx++;
        }

        self::finalizeTableSheet($sheet, $headerRow, max($headerRow, $rowIdx - 1), count($headers));
    }

    /** @param array<string,mixed> $dataset */
    private static function populateJourneysAndRestsSheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Colaborador', 'Fecha laboral', 'Tipo de jornada', 'Segmentos efectivos de trabajo',
            'Horas programadas', 'Horas efectivamente trabajadas', 'Descansos programados', 'Descansos acreditados',
            'Descansos computables como trabajo (LFT Art. 64)', 'Tiempo extraordinario candidato',
            'Tiempo extraordinario reconocido', 'Revisión efectiva del cálculo', 'Estado de completitud (Nivel 2)', 'Naturaleza del resultado',
        ];
        $headerRow = self::writeBannerAndHeader($sheet, 'JORNADAS Y DESCANSOS — SEPARACIÓN DE PROGRAMACIÓN VS. ACREDITACIÓN', $dataset, $headers);
        $rowIdx = $headerRow + 1;
        $firstDataRow = $rowIdx;

        foreach (is_array($dataset['journeys_and_rests_rows'] ?? null) ? $dataset['journeys_and_rests_rows'] : [] as $r) {
            self::setText($sheet, 1, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['labor_date'] ?? '');
            self::setText($sheet, 3, $rowIdx, $r['shift_type'] ?? '');
            self::setText($sheet, 4, $rowIdx, $r['work_segments_detail'] ?? '');
            self::setDuration($sheet, 5, $rowIdx, $r['scheduled_seconds'] ?? null);
            self::setDuration($sheet, 6, $rowIdx, $r['worked_seconds'] ?? null);
            self::setDuration($sheet, 7, $rowIdx, $r['rest_scheduled_seconds'] ?? null);
            self::setDuration($sheet, 8, $rowIdx, $r['rest_credited_seconds'] ?? null);
            self::setDuration($sheet, 9, $rowIdx, $r['rest_computable_as_work_seconds'] ?? null);
            self::setDuration($sheet, 10, $rowIdx, $r['extraordinary_candidate_seconds'] ?? null);
            self::setDuration($sheet, 11, $rowIdx, $r['extraordinary_recognized_seconds'] ?? null);
            self::setText($sheet, 12, $rowIdx, $r['effective_calc_revision'] ?? '');
            self::setText($sheet, 13, $rowIdx, $r['completeness_status'] ?? '');
            self::setText($sheet, 14, $rowIdx, $r['result_nature'] ?? '');
            $rowIdx++;
        }

        $lastDataRow = $rowIdx - 1;
        $totalRow = $rowIdx;
        self::setText($sheet, 1, $totalRow, 'TOTALES');
        if ($lastDataRow >= $firstDataRow) {
            foreach ([5, 6, 7, 8, 10] as $cIdx) {
                self::setSafeDurationSum($sheet, $cIdx, $totalRow, $firstDataRow, $lastDataRow);
            }
            self::setText($sheet, 9, $totalRow, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
            self::setText($sheet, 11, $totalRow, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
        } else {
            self::setText($sheet, 5, $totalRow, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
            self::setText($sheet, 6, $totalRow, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
        }
        self::styleTotalsRow($sheet, $totalRow, count($headers));
        self::finalizeTableSheet($sheet, $headerRow, $totalRow, count($headers), true, max($headerRow, $lastDataRow));
    }

    /** @param array<string,mixed> $dataset */
    private static function populateTechnicalIncidencesSheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Colaborador', 'Periodo original de incidencia', 'Fechas en el periodo consultado', 'Tipo de incidencia', 'Motivo autorizado para consulta',
            'Estado', 'Fecha de autorización', 'Responsable autorizado', 'Efecto sobre la jornada',
            'Horas asociadas', 'Revisión efectiva',
        ];
        $headerRow = self::writeBannerAndHeader($sheet, 'INCIDENCIAS ADMINISTRATIVAS — REVISIONES EFECTIVAS', $dataset, $headers);
        $rowIdx = $headerRow + 1;

        foreach (is_array($dataset['incidences_rows'] ?? null) ? $dataset['incidences_rows'] : [] as $r) {
            self::setText($sheet, 1, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['original_date_range'] ?? ($r['date_range'] ?? ''));
            self::setText($sheet, 3, $rowIdx, $r['overlap_date_range'] ?? ($r['date_range'] ?? ''));
            self::setText($sheet, 4, $rowIdx, $r['type_label'] ?? '');
            self::setText($sheet, 5, $rowIdx, $r['authorized_reason'] ?? '');
            self::setText($sheet, 6, $rowIdx, $r['status_label'] ?? '');
            self::setText($sheet, 7, $rowIdx, $r['authorized_at_local'] ?? 'Pendiente / No aplica');
            self::setText($sheet, 8, $rowIdx, $r['responsible_name'] ?? '');
            self::setText($sheet, 9, $rowIdx, $r['journey_effect'] ?? '');
            self::setDuration($sheet, 10, $rowIdx, $r['associated_seconds'] ?? null);
            self::setText($sheet, 11, $rowIdx, 'Rev. ' . (int) ($r['effective_revision'] ?? 1));

            if (!empty($r['is_pending'])) {
                self::tintRow($sheet, $rowIdx, count($headers), self::COLOR_WARN_BG);
            }
            $rowIdx++;
        }

        self::finalizeTableSheet($sheet, $headerRow, max($headerRow, $rowIdx - 1), count($headers));
    }

    /** @param array<string,mixed> $dataset */
    private static function populateLaborComplianceSheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Colaborador', 'Semana de evaluación laboral (Lun–Dom)', 'Límite semanal aplicable', 'Horas trabajadas',
            'Horas ordinarias (referencia)', 'Horas extraordinarias candidatas', 'Días de descanso observados',
            'Trabajo en domingo', 'Trabajo en festivos', 'Posibles excesos', 'Estado de verificación',
        ];
        $headerRow = self::writeBannerAndHeader($sheet, 'CUMPLIMIENTO LABORAL — CONTROLES AUD01.5 POR SEMANA LABORAL', $dataset, $headers);
        $rowIdx = $headerRow + 1;

        foreach (is_array($dataset['compliance_rows'] ?? null) ? $dataset['compliance_rows'] : [] as $r) {
            self::setText($sheet, 1, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['evaluation_week'] ?? '');
            self::setText($sheet, 3, $rowIdx, $r['weekly_limit_label'] ?? '');
            self::setDuration($sheet, 4, $rowIdx, $r['worked_seconds'] ?? null);
            self::setDuration($sheet, 5, $rowIdx, $r['ordinary_seconds'] ?? null);
            self::setDuration($sheet, 6, $rowIdx, $r['extraordinary_candidate_seconds'] ?? null);
            self::setInt($sheet, 7, $rowIdx, (int) ($r['rest_days_observed'] ?? 0));
            self::setDuration($sheet, 8, $rowIdx, $r['sunday_worked_seconds'] ?? null);
            self::setDuration($sheet, 9, $rowIdx, $r['holiday_worked_seconds'] ?? null);
            self::setText($sheet, 10, $rowIdx, $r['possible_excess_text'] ?? '');
            self::setText($sheet, 11, $rowIdx, $r['verification_state'] ?? '');

            $stateText = (string) ($r['verification_state'] ?? '');
            if (str_contains($stateText, 'Requiere revisión') || str_contains($stateText, 'Provisional')) {
                self::tintRow($sheet, $rowIdx, count($headers), self::COLOR_WARN_BG);
            }
            $rowIdx++;
        }

        self::finalizeTableSheet($sheet, $headerRow, max($headerRow, $rowIdx - 1), count($headers));
    }

    /** @param array<string,mixed> $dataset */
    private static function populateTechnicalPayrollSummarySheet(Worksheet $sheet, array $dataset): void
    {
        $headers = [
            'Número de colaborador', 'Nombre', 'Puesto', 'Estación de adscripción', 'Estación donde trabajó',
            'Días trabajados', 'Días de descanso', 'Faltas acreditadas', 'Vacaciones', 'Permisos',
            'Incapacidades', 'Jornadas incompletas', 'Incidencias pendientes', 'Horas programadas ([h]:mm)',
            'Horas programadas (decimal)', 'Horas trabajadas ([h]:mm)', 'Horas trabajadas (decimal)',
            'Tiempo de retardo ([h]:mm)', 'Tiempo de retardo (decimal)', 'Salida anticipada ([h]:mm)',
            'Salida anticipada (decimal)', 'Horas fuera de horario ([h]:mm)', 'Horas fuera de horario (decimal)',
            'Trabajo en domingo ([h]:mm)', 'Trabajo en domingo (decimal)', 'Trabajo en festivos ([h]:mm)',
            'Trabajo en festivos (decimal)', 'Referencia documental Nómina', 'Estado de completitud',
        ];

        $headerRow = self::writeBannerAndHeader($sheet, 'CONSOLIDADO TÉCNICO DE NÓMINA Y ASISTENCIA (NOM-01 · NO MONETARIO)', $dataset, $headers);
        $rowIdx = $headerRow + 1;
        $firstDataRow = $rowIdx;

        foreach (is_array($dataset['summary_rows'] ?? null) ? $dataset['summary_rows'] : [] as $r) {
            self::setText($sheet, 1, $rowIdx, $r['employee_number'] ?? '');
            self::setText($sheet, 2, $rowIdx, $r['worker_name'] ?? '');
            self::setText($sheet, 3, $rowIdx, $r['position_name'] ?? '');
            self::setText($sheet, 4, $rowIdx, $r['adscription_station'] ?? '');
            self::setText($sheet, 5, $rowIdx, $r['worked_station'] ?? '');
            self::setInt($sheet, 6, $rowIdx, (int) ($r['worked_days'] ?? 0));
            self::setInt($sheet, 7, $rowIdx, (int) ($r['rest_days'] ?? 0));
            self::setInt($sheet, 8, $rowIdx, (int) ($r['credited_absences'] ?? 0));
            self::setInt($sheet, 9, $rowIdx, (int) ($r['vacations'] ?? 0));
            self::setInt($sheet, 10, $rowIdx, (int) ($r['permissions'] ?? 0));
            self::setInt($sheet, 11, $rowIdx, (int) ($r['disabilities'] ?? 0));
            self::setInt($sheet, 12, $rowIdx, (int) ($r['incomplete_journeys'] ?? 0));
            self::setInt($sheet, 13, $rowIdx, (int) ($r['pending_incidences'] ?? 0));
            self::setDuration($sheet, 14, $rowIdx, $r['scheduled_seconds'] ?? null);
            self::setDecimalHours($sheet, 15, $rowIdx, $r['scheduled_seconds'] ?? null);
            self::setDuration($sheet, 16, $rowIdx, $r['worked_seconds'] ?? null);
            self::setDecimalHours($sheet, 17, $rowIdx, $r['worked_seconds'] ?? null);
            self::setDuration($sheet, 18, $rowIdx, $r['tardiness_seconds'] ?? null);
            self::setDecimalHours($sheet, 19, $rowIdx, $r['tardiness_seconds'] ?? null);
            self::setDuration($sheet, 20, $rowIdx, $r['early_departure_seconds'] ?? null);
            self::setDecimalHours($sheet, 21, $rowIdx, $r['early_departure_seconds'] ?? null);
            self::setDuration($sheet, 22, $rowIdx, $r['outside_schedule_seconds'] ?? null);
            self::setDecimalHours($sheet, 23, $rowIdx, $r['outside_schedule_seconds'] ?? null);
            self::setDuration($sheet, 24, $rowIdx, $r['sunday_worked_seconds'] ?? null);
            self::setDecimalHours($sheet, 25, $rowIdx, $r['sunday_worked_seconds'] ?? null);
            self::setDuration($sheet, 26, $rowIdx, $r['holiday_worked_seconds'] ?? null);
            self::setDecimalHours($sheet, 27, $rowIdx, $r['holiday_worked_seconds'] ?? null);
            self::setText($sheet, 28, $rowIdx, $r['payroll_reference_summary'] ?? '');
            self::setText($sheet, 29, $rowIdx, $r['completeness_status'] ?? '');

            if (((int) ($r['incomplete_journeys'] ?? 0)) > 0 || ((int) ($r['pending_incidences'] ?? 0)) > 0) {
                self::tintRow($sheet, $rowIdx, count($headers), self::COLOR_WARN_BG);
            }
            $rowIdx++;
        }

        $lastDataRow = $rowIdx - 1;
        $totalRow = $rowIdx;
        $gt = is_array($dataset['grand_totals'] ?? null) ? $dataset['grand_totals'] : [];
        self::setText($sheet, 1, $totalRow, self::totalsRowPrefix($gt));
        if ($lastDataRow >= $firstDataRow) {
            foreach ([6, 7, 8, 9, 10, 11, 12, 13] as $intCol) {
                self::setSafeIntSum($sheet, $intCol, $totalRow, $firstDataRow, $lastDataRow);
            }
            foreach ([14, 16, 18, 20, 22, 24, 26] as $durCol) {
                self::setSafeDurationSum($sheet, $durCol, $totalRow, $firstDataRow, $lastDataRow);
            }
            foreach ([15, 17, 19, 21, 23, 25, 27] as $decCol) {
                self::setSafeDecimalSum($sheet, $decCol, $totalRow, $firstDataRow, $lastDataRow);
            }
        }
        self::setText($sheet, 29, $totalRow, self::perMetricTotalsSummary($gt));
        self::styleTotalsRow($sheet, $totalRow, count($headers));
        self::finalizeTableSheet($sheet, $headerRow, $totalRow, count($headers), true, max($headerRow, $lastDataRow));
    }

    /** @param array<string,mixed> $dataset */
    private static function populateTraceabilitySheet(Worksheet $sheet, array $dataset, string $reportTitle): void
    {
        $t = is_array($dataset['traceability'] ?? null) ? $dataset['traceability'] : [];
        $headers = ['Concepto de trazabilidad', 'Detalle verificado'];
        $headerRow = self::writeBannerAndHeader($sheet, 'TRAZABILIDAD Y CRITERIOS TÉCNICOS — ' . $reportTitle, $dataset, $headers);
        $rowIdx = $headerRow + 1;

        $pairs = [
            ['Fecha y hora de generación (local)', $t['generated_at_local'] ?? ''],
            ['Fecha y hora de generación (UTC)', $t['generated_at_utc'] ?? ''],
            ['Usuario autorizado', $t['authorized_user'] ?? ''],
            ['Estación / Localidad', ($t['workplace_name'] ?? '') . ' (ID canónico ' . (int) ($t['workplace_id'] ?? 0) . ')'],
            ['Periodo consultado', ($t['period_label'] ?? '') . ' [' . ($t['period_start'] ?? '') . ' a ' . ($t['period_end'] ?? '') . ']'],
            ['Periodicidad de nómina de la estación', $t['payroll_periodicity'] ?? ''],
            ['Zona horaria institucional aplicada', $t['timezone'] ?? ''],
            ['Filtros aplicados', $t['filters_applied'] ?? ''],
            ['Fuentes de información', $t['data_sources'] ?? ''],
            ['Criterio de revisión efectiva', $t['effective_revision_criterion'] ?? ''],
            ['Unidad original de cálculo', $t['original_unit'] ?? ''],
            ['Criterio de conversión y redondeo', $t['conversion_and_rounding'] ?? ''],
            ['Estado del periodo', $t['period_state'] ?? ''],
            ['Alcance y aviso legal', $t['legal_disclaimer'] ?? ''],
        ];
        foreach (is_array($t['limitations'] ?? null) ? $t['limitations'] : [] as $idx => $lim) {
            $pairs[] = ['Limitación de datos #' . ($idx + 1), (string) $lim];
        }

        foreach ($pairs as [$k, $v]) {
            self::setText($sheet, 1, $rowIdx, $k);
            self::setText($sheet, 2, $rowIdx, $v);
            $sheet->getStyle('A' . $rowIdx)->getFont()->setBold(true);
            $sheet->getStyle('B' . $rowIdx)->getAlignment()->setWrapText(true);
            $rowIdx++;
        }

        $sheet->getColumnDimension('A')->setWidth(38);
        $sheet->getColumnDimension('B')->setWidth(96);
        self::finalizeTableSheet($sheet, $headerRow, $rowIdx - 1, 2, false);
    }

    // -----------------------------------------------------------------------
    // SHARED STYLING & ANTI-FALSE-ZERO FORMULA HELPERS
    // -----------------------------------------------------------------------

    /** @param array<string,mixed> $gt */
    private static function totalsRowPrefix(array $gt): string
    {
        return match ((string) ($gt['totals_state'] ?? 'none')) {
            'complete' => 'TOTALES GENERALES',
            'partial' => 'TOTALES PARCIALES',
            default => 'TOTALES DISPONIBLES',
        };
    }

    /** Independent per-metric completeness label for Personal totals row (§2). @param array<string,mixed> $gt */
    private static function perMetricTotalsSummary(array $gt): string
    {
        $mc = is_array($gt['metric_completeness'] ?? null) ? $gt['metric_completeness'] : [];
        $sched = is_array($mc['scheduled_seconds'] ?? null) ? $mc['scheduled_seconds'] : null;
        $worked = is_array($mc['worked_seconds'] ?? null) ? $mc['worked_seconds'] : null;
        $parts = [];
        if ($sched !== null) {
            $parts[] = ($sched['state'] === 'partial' ? 'Hrs prog. parciales' : 'Hrs prog.') . ': ' . $sched['determined_count'] . '/' . $sched['total_workers'];
        }
        if ($worked !== null) {
            $parts[] = ($worked['state'] === 'complete' ? 'Asistencia completa' : ($worked['state'] === 'partial' ? 'Asistencia parcial' : 'Sin evaluación de asistencia')) . ': ' . $worked['determined_count'] . '/' . $worked['total_workers'];
        }
        if ($parts !== []) {
            $summary = implode(' · ', $parts);
            if (($gt['totals_state'] ?? 'none') === 'none') {
                $summary .= ' (0 faltas acreditadas ≠ asistencia completa)';
            }
            return $summary;
        }
        return (string) ($gt['totals_status_label'] ?? 'Sin evaluación de asistencia');
    }

    /** Safe SUM formula for integer counts. */
    private static function setSafeIntSum(Worksheet $sheet, int $colIndex, int $totalRow, int $firstDataRow, int $lastDataRow): void
    {
        $colL = Coordinate::stringFromColumnIndex($colIndex);
        $sheet->setCellValue($colL . $totalRow, "=IF(COUNT({$colL}{$firstDataRow}:{$colL}{$lastDataRow})=0,\"No determinado\",SUM({$colL}{$firstDataRow}:{$colL}{$lastDataRow}))");
        $sheet->getStyle($colL . $totalRow)->getNumberFormat()->setFormatCode('#,##0');
    }

    /** Safe SUM formula for [h]:mm durations — prevents false 0:00 when all rows are "No determinado" (§3). */
    private static function setSafeDurationSum(Worksheet $sheet, int $colIndex, int $totalRow, int $firstDataRow, int $lastDataRow): void
    {
        $colL = Coordinate::stringFromColumnIndex($colIndex);
        $sheet->setCellValue($colL . $totalRow, "=IF(COUNT({$colL}{$firstDataRow}:{$colL}{$lastDataRow})=0,\"No determinado\",SUM({$colL}{$firstDataRow}:{$colL}{$lastDataRow}))");
        $sheet->getStyle($colL . $totalRow)->getNumberFormat()->setFormatCode(ChecadorDurationFormatter::EXCEL_DURATION_FORMAT);
    }

    /** Safe SUM formula for 0.00 decimal hours — prevents false 0.00 when all rows are "No determinado" (§3). */
    private static function setSafeDecimalSum(Worksheet $sheet, int $colIndex, int $totalRow, int $firstDataRow, int $lastDataRow): void
    {
        $colL = Coordinate::stringFromColumnIndex($colIndex);
        $sheet->setCellValue($colL . $totalRow, "=IF(COUNT({$colL}{$firstDataRow}:{$colL}{$lastDataRow})=0,\"No determinado\",SUM({$colL}{$firstDataRow}:{$colL}{$lastDataRow}))");
        $sheet->getStyle($colL . $totalRow)->getNumberFormat()->setFormatCode(ChecadorDurationFormatter::EXCEL_DECIMAL_HOURS_FORMAT);
    }

    /**
     * @param array<string,mixed> $dataset
     * @param list<string> $headers
     */
    private static function writeBannerAndHeader(Worksheet $sheet, string $title, array $dataset, array $headers): int
    {
        $colCount = count($headers);
        $lastCol = Coordinate::stringFromColumnIndex($colCount);
        $wpName = (string) ($dataset['workplace']['nombre'] ?? 'Estación autorizada');
        $periodLabel = (string) ($dataset['period']['label'] ?? '');
        $periodState = (string) ($dataset['period']['period_state_label'] ?? '');

        $sheet->mergeCells("A1:{$lastCol}1");
        $sheet->setCellValueExplicit('A1', ChecadorDurationFormatter::sanitizeSpreadsheetText('ADMON GAS · ' . $title), DataType::TYPE_STRING);
        $sheet->getStyle("A1:{$lastCol}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_PRIMARY_BG]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);

        $sheet->mergeCells("A2:{$lastCol}2");
        $scopeLabel = (string) ($dataset['export_scope']['label'] ?? ($dataset['grand_totals']['scope_summary'] ?? 'Todo el personal autorizado'));
        $subtitle = sprintf('Estación: %s  |  Alcance: %s  |  Periodo: %s  |  %s', $wpName, $scopeLabel, $periodLabel, $periodState);
        $sheet->setCellValueExplicit('A2', ChecadorDurationFormatter::sanitizeSpreadsheetText($subtitle), DataType::TYPE_STRING);
        $sheet->getStyle("A2:{$lastCol}2")->applyFromArray([
            'font' => ['italic' => true, 'size' => 9.5, 'color' => ['rgb' => '2C3E50']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_BANNER_BG]],
        ]);
        $sheet->getRowDimension(2)->setRowHeight(18);

        $headerRow = 4;
        foreach ($headers as $idx => $label) {
            $colL = Coordinate::stringFromColumnIndex($idx + 1);
            $sheet->setCellValueExplicit($colL . $headerRow, ChecadorDurationFormatter::sanitizeSpreadsheetText($label), DataType::TYPE_STRING);
        }
        $sheet->getStyle("A{$headerRow}:{$lastCol}{$headerRow}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_SECONDARY_BG]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(28);

        return $headerRow;
    }

    private static function finalizeTableSheet(Worksheet $sheet, int $headerRow, int $lastRow, int $colCount, bool $autoWidth = true, ?int $autoFilterEndRow = null): void
    {
        $lastCol = Coordinate::stringFromColumnIndex($colCount);
        $sheet->freezePane('A' . ($headerRow + 1));
        $filterEnd = $autoFilterEndRow ?? $lastRow;
        if ($filterEnd >= $headerRow) {
            $sheet->setAutoFilter("A{$headerRow}:{$lastCol}{$filterEnd}");
        }
        if ($lastRow >= $headerRow) {
            $sheet->getStyle("A{$headerRow}:{$lastCol}{$lastRow}")->getBorders()->getAllBorders()->applyFromArray([
                'borderStyle' => Border::BORDER_THIN,
                'color' => ['rgb' => self::COLOR_BORDER],
            ]);
        }
        if ($autoWidth) {
            for ($c = 1; $c <= $colCount; $c++) {
                $colL = Coordinate::stringFromColumnIndex($c);
                $sheet->getColumnDimension($colL)->setAutoSize(true);
            }
        }
        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
    }

    private static function styleTotalsRow(Worksheet $sheet, int $rowIdx, int $colCount): void
    {
        $lastCol = Coordinate::stringFromColumnIndex($colCount);
        $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->applyFromArray([
            'font' => ['bold' => true, 'size' => 10],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::COLOR_TOTAL_BG]],
        ]);
    }

    private static function tintRow(Worksheet $sheet, int $rowIdx, int $colCount, string $rgb): void
    {
        $lastCol = Coordinate::stringFromColumnIndex($colCount);
        $sheet->getStyle("A{$rowIdx}:{$lastCol}{$rowIdx}")->getFill()
            ->setFillType(Fill::FILL_SOLID)
            ->getStartColor()->setRGB($rgb);
    }

    private static function setText(Worksheet $sheet, int $colIndex, int $rowIdx, mixed $value): void
    {
        $colL = Coordinate::stringFromColumnIndex($colIndex);
        $sheet->setCellValueExplicit($colL . $rowIdx, ChecadorDurationFormatter::sanitizeSpreadsheetText($value), DataType::TYPE_STRING);
    }

    private static function setInt(Worksheet $sheet, int $colIndex, int $rowIdx, int $value): void
    {
        $colL = Coordinate::stringFromColumnIndex($colIndex);
        $sheet->setCellValueExplicit($colL . $rowIdx, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($colL . $rowIdx)->getNumberFormat()->setFormatCode('#,##0');
    }

    /** Write numeric Excel duration (seconds / 86400) with [h]:mm format, or "No determinado" when null. */
    private static function setDuration(Worksheet $sheet, int $colIndex, int $rowIdx, ?int $seconds): void
    {
        $colL = Coordinate::stringFromColumnIndex($colIndex);
        $excelVal = ChecadorDurationFormatter::toExcelDuration($seconds);
        if ($excelVal === null) {
            self::setText($sheet, $colIndex, $rowIdx, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
            return;
        }
        $sheet->setCellValueExplicit($colL . $rowIdx, $excelVal, DataType::TYPE_NUMERIC);
        $sheet->getStyle($colL . $rowIdx)->getNumberFormat()->setFormatCode(ChecadorDurationFormatter::EXCEL_DURATION_FORMAT);
    }

    /** Write numeric decimal hours (seconds / 3600) with 0.00 format, or "No determinado" when null. */
    private static function setDecimalHours(Worksheet $sheet, int $colIndex, int $rowIdx, ?int $seconds): void
    {
        $colL = Coordinate::stringFromColumnIndex($colIndex);
        $decVal = ChecadorDurationFormatter::toDecimalHours($seconds);
        if ($decVal === null) {
            self::setText($sheet, $colIndex, $rowIdx, ChecadorDurationFormatter::NOT_DETERMINED_LABEL);
            return;
        }
        $sheet->setCellValueExplicit($colL . $rowIdx, $decVal, DataType::TYPE_NUMERIC);
        $sheet->getStyle($colL . $rowIdx)->getNumberFormat()->setFormatCode(ChecadorDurationFormatter::EXCEL_DECIMAL_HOURS_FORMAT);
    }
}
