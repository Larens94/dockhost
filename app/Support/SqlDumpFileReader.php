<?php

// SqlDumpFileReader.php — Read a mariadb-dump file (.sql or .sql.gz) one statement at a time.
//
// exports: SqlDumpFileReader | SqlDumpFileReader::statements(string $path): Generator | SqlDumpFileReader::isComplete(string $path): bool
// used_by: app/Services/Hosting/DomainBackupManager.php
// rules:   Never load the whole dump in memory: site databases can exceed the panel memory_limit.
//          Only for mariadb-dump/mysqldump files, which escape newlines inside values. Uploaded dumps use SqlDumpStatementSplitter.
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_restore | Streaming restore of Dokploy S3 dumps
// message:

namespace App\Support;

use Generator;
use RuntimeException;

class SqlDumpFileReader
{
    /**
     * Rules: follows DELIMITER lines, so triggers and routines stay in one statement.
     *
     * @return Generator<int, string>
     */
    public static function statements(string $path): Generator
    {
        $delimiter = ';';
        $buffer = '';

        foreach (self::lines($path) as $line) {
            $trimmed = rtrim($line);

            if (preg_match('/^DELIMITER\s+(\S+)$/i', $trimmed, $matches) === 1) {
                $delimiter = $matches[1];

                continue;
            }

            if ($buffer === '' && ($trimmed === '' || str_starts_with($trimmed, '--'))) {
                continue;
            }

            $buffer .= $line;

            if (str_ends_with($trimmed, $delimiter)) {
                yield substr(rtrim($buffer), 0, -strlen($delimiter));
                $buffer = '';
            }
        }

        if (trim($buffer) !== '') {
            yield trim($buffer);
        }
    }

    /**
     * Rules: mariadb-dump writes «-- Dump completed» as its last line. Without it the file is cut, encrypted or not a dump.
     */
    public static function isComplete(string $path): bool
    {
        $last = '';

        foreach (self::lines($path) as $line) {
            if (trim($line) !== '') {
                $last = $line;
            }
        }

        return str_starts_with($last, '-- Dump completed');
    }

    /**
     * @return Generator<int, string>
     */
    private static function lines(string $path): Generator
    {
        $handle = @gzopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('Cannot open the SQL dump.');
        }

        try {
            while (($line = @gzgets($handle)) !== false) {
                yield $line;
            }
        } finally {
            gzclose($handle);
        }
    }
}
