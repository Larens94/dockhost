<?php

// SqlDumpFileReaderTest.php — Statements read from mariadb-dump files.
//
// exports: SqlDumpFileReaderTest
// used_by: none
// rules:   none
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_restore | Triggers, comments, cut files

namespace Tests\Unit;

use App\Support\SqlDumpFileReader;
use PHPUnit\Framework\TestCase;

class SqlDumpFileReaderTest extends TestCase
{
    private const DUMP = <<<'SQL'
        /*M!999999\- enable the sandbox mode */
        -- MariaDB dump
        --
        CREATE TABLE `t` (
          `id` int(11) NOT NULL
        );
        INSERT INTO `t` VALUES (1,'a;b'),
        (2,'riga\nnuova -- x');
        DELIMITER ;;
        CREATE TRIGGER `tr` BEFORE INSERT ON `t` FOR EACH ROW BEGIN
          SET NEW.id = 1;
        END ;;
        DELIMITER ;
        -- Dump completed on 2026-12-24
        SQL;

    public function test_it_reads_plain_and_compressed_dumps_statement_by_statement(): void
    {
        foreach ([self::DUMP, gzencode(self::DUMP)] as $contents) {
            $statements = $this->withFile($contents, fn (string $path): array => iterator_to_array(SqlDumpFileReader::statements($path), false));

            $this->assertCount(3, $statements);
            $this->assertStringContainsString('CREATE TABLE `t`', $statements[0]);
            $this->assertStringEndsWith("(2,'riga\\nnuova -- x')", $statements[1]);
            $this->assertStringStartsWith('CREATE TRIGGER', $statements[2]);
            $this->assertStringContainsString("SET NEW.id = 1;\nEND", $statements[2]);
        }
    }

    public function test_a_cut_or_unreadable_file_is_not_complete(): void
    {
        $gz = gzencode(self::DUMP);

        $this->assertTrue($this->withFile($gz, SqlDumpFileReader::isComplete(...)));
        $this->assertFalse($this->withFile(substr($gz, 0, -60), SqlDumpFileReader::isComplete(...)));
        $this->assertFalse($this->withFile('<html>404</html>', SqlDumpFileReader::isComplete(...)));
        $this->assertFalse($this->withFile('', SqlDumpFileReader::isComplete(...)));
    }

    private function withFile(string $contents, callable $callback): mixed
    {
        $path = tempnam(sys_get_temp_dir(), 'dump-test-');
        file_put_contents($path, $contents);

        try {
            return $callback($path);
        } finally {
            unlink($path);
        }
    }
}
