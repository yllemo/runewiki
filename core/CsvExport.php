<?php
class CsvExport
{
    public static function encode(array $rows): string
    {
        $stream = fopen('php://temp', 'w+'); fwrite($stream, "\xEF\xBB\xBF");
        foreach ($rows as $row) {
            $row = array_map(static function ($value): string {
                $value = (string)($value ?? '');
                return preg_match('/^[\s]*[=+@-]|^[\t\r\n]/u', $value) ? "'" . $value : $value;
            }, $row);
            fputcsv($stream, $row, ';', '"', '', "\r\n");
        }
        rewind($stream); $csv = stream_get_contents($stream); fclose($stream); return $csv;
    }
}
