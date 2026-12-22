<?php

namespace App\Services;

use Carbon\Carbon;
use Google\Client as GoogleClient;
use Google\Service\Sheets;
use Google\Service\Sheets\BatchUpdateSpreadsheetRequest;
use Google\Service\Sheets\ValueRange;
use RuntimeException;

/**
 * Wrapper mínimo sobre la API de Google Sheets, pensado para planillas que
 * las personas TAMBIÉN editan a mano:
 *
 * - las columnas se ubican por el texto del encabezado (fila 1), nunca por
 *   posición fija: si mueven o agregan columnas, se sigue escribiendo bien;
 * - las columnas nuevas se agregan al final, sin tocar las existentes;
 * - las filas se agregan abajo de todo (append), sin pisar nada;
 * - el borrado por antigüedad solo toca filas cuya "Fecha" se puede leer.
 */
class GoogleSheetsService
{
    private ?Sheets $service = null;

    /** @var array<string, array<string, int>> spreadsheetId => [título pestaña => sheetId] */
    private array $tabsCache = [];

    public function credentialsPath(): string
    {
        return (string) config('services.google_sheets.credentials');
    }

    public function isConfigured(): bool
    {
        return is_file($this->credentialsPath());
    }

    /** Email con el que hay que compartir cada planilla (como Editor). */
    public function serviceAccountEmail(): ?string
    {
        if (!$this->isConfigured()) {
            return null;
        }
        $json = json_decode((string) file_get_contents($this->credentialsPath()), true);
        return $json['client_email'] ?? null;
    }

    private function sheets(): Sheets
    {
        if ($this->service) {
            return $this->service;
        }

        if (!$this->isConfigured()) {
            throw new RuntimeException('Falta el archivo de credenciales de Google (' . $this->credentialsPath() . ').');
        }

        $client = new GoogleClient();
        $client->setApplicationName('Etiquecosas');
        $client->setAuthConfig($this->credentialsPath());
        $client->setScopes([Sheets::SPREADSHEETS]);

        return $this->service = new Sheets($client);
    }

    /** Título de la planilla y sus pestañas. Sirve para probar el acceso. */
    public function spreadsheetInfo(string $spreadsheetId): array
    {
        $spreadsheet = $this->sheets()->spreadsheets->get($spreadsheetId, ['fields' => 'properties.title,sheets.properties']);

        $tabs = [];
        foreach ($spreadsheet->getSheets() as $sheet) {
            $props = $sheet->getProperties();
            $tabs[] = ['title' => $props->getTitle(), 'sheet_id' => $props->getSheetId()];
        }

        $this->tabsCache[$spreadsheetId] = array_column($tabs, 'sheet_id', 'title');

        return [
            'title' => $spreadsheet->getProperties()->getTitle(),
            'tabs' => $tabs,
        ];
    }

    /** sheetId numérico de la pestaña, o null si no existe. */
    public function tabId(string $spreadsheetId, string $tab): ?int
    {
        if (!isset($this->tabsCache[$spreadsheetId])) {
            $this->spreadsheetInfo($spreadsheetId);
        }
        return $this->tabsCache[$spreadsheetId][$tab] ?? null;
    }

    /** Crea la pestaña si no existe y devuelve su sheetId. */
    public function ensureTab(string $spreadsheetId, string $tab): int
    {
        $id = $this->tabId($spreadsheetId, $tab);
        if ($id !== null) {
            return $id;
        }

        $response = $this->sheets()->spreadsheets->batchUpdate($spreadsheetId, new BatchUpdateSpreadsheetRequest([
            'requests' => [['addSheet' => ['properties' => ['title' => $tab]]]],
        ]));

        $id = $response->getReplies()[0]->getAddSheet()->getProperties()->getSheetId();
        $this->tabsCache[$spreadsheetId][$tab] = $id;

        return $id;
    }

    /** Encabezados actuales (fila 1), tal cual están escritos. */
    public function headers(string $spreadsheetId, string $tab): array
    {
        $values = $this->sheets()->spreadsheets_values->get($spreadsheetId, self::range($tab, '1:1'))->getValues();
        return array_map(fn ($v) => trim((string) $v), $values[0] ?? []);
    }

    /**
     * Se asegura de que existan todas las columnas pedidas. Las que faltan se
     * agregan a la derecha de la última columna con encabezado; las que ya
     * existen (comparando sin mayúsculas ni tildes) no se tocan.
     *
     * @return array encabezados finales de la fila 1
     */
    public function ensureHeaders(string $spreadsheetId, string $tab, array $wanted): array
    {
        $headers = $this->headers($spreadsheetId, $tab);
        // Quita celdas vacías al final de la fila 1 (formato sin texto).
        while ($headers && end($headers) === '') {
            array_pop($headers);
        }

        $existing = array_map([self::class, 'normalize'], $headers);
        $missing = [];
        foreach ($wanted as $header) {
            $key = self::normalize($header);
            if (!in_array($key, $existing, true)) {
                $missing[] = $header;
                $existing[] = $key;
            }
        }

        if (!$missing) {
            return $headers;
        }

        $startCol = self::columnLetter(count($headers) + 1);
        $this->sheets()->spreadsheets_values->update(
            $spreadsheetId,
            self::range($tab, $startCol . '1'),
            new ValueRange(['values' => [$missing]]),
            ['valueInputOption' => 'RAW']
        );

        return array_merge($headers, $missing);
    }

    /**
     * Agrega filas al final. Cada fila es [encabezado => valor]; se ubica cada
     * valor en la columna cuyo encabezado coincide.
     */
    public function appendRows(string $spreadsheetId, string $tab, array $headers, array $assocRows): void
    {
        if (!$assocRows) {
            return;
        }

        $index = [];
        foreach ($headers as $i => $header) {
            $index[self::normalize($header)] ??= $i;
        }

        $values = [];
        foreach ($assocRows as $assoc) {
            $row = array_fill(0, count($headers), '');
            foreach ($assoc as $header => $value) {
                $i = $index[self::normalize($header)] ?? null;
                if ($i !== null) {
                    $row[$i] = self::cell($value);
                }
            }
            $values[] = $row;
        }

        $this->sheets()->spreadsheets_values->append(
            $spreadsheetId,
            self::range($tab, 'A1'),
            new ValueRange(['values' => $values]),
            // USER_ENTERED: la fecha ISO (2026-12-20) queda como fecha real de
            // Sheets, ordenable y filtrable. Los textos se protegen en cell().
            ['valueInputOption' => 'USER_ENTERED', 'insertDataOption' => 'INSERT_ROWS']
        );
    }

    /**
     * Borra las filas (desde la 2) cuya columna $dateHeader es anterior a
     * $cutoff. Las filas sin fecha o con una fecha que no se puede leer NO se
     * borran. Devuelve cuántas filas se borraron.
     */
    public function deleteRowsOlderThan(string $spreadsheetId, string $tab, string $dateHeader, Carbon $cutoff): int
    {
        $sheetId = $this->tabId($spreadsheetId, $tab);
        if ($sheetId === null) {
            return 0;
        }

        $headers = $this->headers($spreadsheetId, $tab);
        $col = array_search(self::normalize($dateHeader), array_map([self::class, 'normalize'], $headers), true);
        if ($col === false) {
            return 0;
        }

        $letter = self::columnLetter($col + 1);
        $values = $this->sheets()->spreadsheets_values->get(
            $spreadsheetId,
            self::range($tab, "{$letter}2:{$letter}"),
            ['valueRenderOption' => 'UNFORMATTED_VALUE', 'dateTimeRenderOption' => 'SERIAL_NUMBER']
        )->getValues() ?? [];

        // Índices 0-based de la grilla (fila 2 de la hoja = índice 1).
        $toDelete = [];
        foreach ($values as $i => $row) {
            $date = self::parseDate($row[0] ?? null);
            if ($date && $date->lt($cutoff)) {
                $toDelete[] = $i + 1;
            }
        }

        if (!$toDelete) {
            return 0;
        }

        // Agrupar en rangos contiguos y borrar de abajo hacia arriba para que
        // los índices de los rangos pendientes no se corran.
        $ranges = [];
        foreach ($toDelete as $rowIndex) {
            $last = count($ranges) - 1;
            if ($last >= 0 && $ranges[$last][1] === $rowIndex) {
                $ranges[$last][1] = $rowIndex + 1;
            } else {
                $ranges[] = [$rowIndex, $rowIndex + 1];
            }
        }

        $requests = [];
        foreach (array_reverse($ranges) as [$start, $end]) {
            $requests[] = ['deleteDimension' => ['range' => [
                'sheetId' => $sheetId,
                'dimension' => 'ROWS',
                'startIndex' => $start,
                'endIndex' => $end,
            ]]];
        }

        $this->sheets()->spreadsheets->batchUpdate($spreadsheetId, new BatchUpdateSpreadsheetRequest(['requests' => $requests]));

        return count($toDelete);
    }

    // ---------------------------------------------------------------------

    public static function normalize(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = strtr($text, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        return preg_replace('/\s+/', ' ', $text);
    }

    public static function columnLetter(int $number): string
    {
        $letter = '';
        while ($number > 0) {
            $mod = ($number - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $number = intdiv($number - 1, 26);
        }
        return $letter;
    }

    private static function range(string $tab, string $a1): string
    {
        return "'" . str_replace("'", "''", $tab) . "'!" . $a1;
    }

    /**
     * Con USER_ENTERED un texto que empieza con = + - @ se interpretaría como
     * fórmula (un nombre cargado por un cliente podría inyectar una). Se le
     * antepone ' para que quede como texto literal.
     */
    private static function cell($value)
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return $value;
        }
        $value = (string) $value;
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@'], true)) {
            return "'" . $value;
        }
        return $value;
    }

    /** Fecha de una celda: número de serie de Sheets o texto d/m/Y, Y-m-d. */
    private static function parseDate($value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || is_float($value)) {
            // Serie de Sheets: días desde 1899-12-30. Valores absurdos se ignoran.
            if ($value < 20000 || $value > 80000) {
                return null;
            }
            return Carbon::create(1899, 12, 30)->addDays((int) floor($value));
        }

        $value = trim((string) $value);
        // j/n aceptan con y sin cero adelante (5/1/2026 y 05/01/2026).
        foreach (['j/n/Y H:i:s', 'j/n/Y H:i', 'j/n/Y', 'j/n/y', 'Y-m-d', 'j-n-Y'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $value);
            $errors = \DateTime::getLastErrors();
            $clean = !$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
            // 'Y' acepta "26" como año 0026: se descarta para que pruebe 'y' (2026).
            if ($date && $clean && (int) $date->format('Y') >= 2000 && (int) $date->format('Y') <= 2100) {
                return Carbon::instance($date);
            }
        }

        return null;
    }
}
