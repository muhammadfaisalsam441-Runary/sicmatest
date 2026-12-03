<?php

namespace App\Support;

use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Helper streaming unduhan CSV dengan UTF-8 BOM agar Excel membaca karakter dengan benar.
 */
final class CsvStream
{
    /**
     * Stream respons unduhan file CSV setelah isi dibentuk di buffer memori.
     *
     * @param  list<string>  $headers
     * @param  iterable<int, list<mixed>>  $rows
     */
    public static function download(string $filename, array $headers, iterable $rows, string $delimiter = ','): StreamedResponse
    {
        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            throw new RuntimeException('Gagal membuka buffer unduhan CSV.');
        }

        try {
            if (fwrite($handle, "\xEF\xBB\xBF") === false) {
                throw new RuntimeException('Gagal menulis penanda UTF-8 CSV.');
            }

            if ($headers !== [] && fputcsv($handle, $headers, $delimiter) === false) {
                throw new RuntimeException('Gagal menulis header kolom CSV.');
            }

            foreach ($rows as $row) {
                if (fputcsv($handle, $row, $delimiter) === false) {
                    throw new RuntimeException('Gagal menulis baris data CSV.');
                }
            }

            rewind($handle);
            $content = stream_get_contents($handle);
            if ($content === false) {
                throw new RuntimeException('Gagal membaca hasil buffer CSV.');
            }
        } finally {
            fclose($handle);
        }

        return response()->streamDownload(static function () use ($content): void {
            echo $content;
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
