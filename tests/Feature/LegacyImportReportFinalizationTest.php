<?php

namespace Tests\Feature;

use App\Console\Commands\ImportLegacyFinanceData;
use RuntimeException;
use Tests\TestCase;

class LegacyImportReportFinalizationTest extends TestCase
{
    public function test_report_destination_is_reserved_before_transaction_and_written_before_commit(): void
    {
        $source = file_get_contents(base_path('app/Console/Commands/ImportLegacyFinanceData.php'));

        $this->assertNotFalse($source);
        $reserve = strpos($source, '$this->createPrivateReportDestination();');
        $targetBegin = strpos($source, '$target->beginTransaction();');
        $write = strpos($source, '$this->writePrivateReport(');
        $targetCommit = strpos($source, '$target->commit();');
        $sourceCommit = strpos($source, '$source->commit();');
        $finalize = strpos($source, '$this->finalizePrivateReport(');

        $this->assertNotFalse($reserve);
        $this->assertNotFalse($targetBegin);
        $this->assertNotFalse($write);
        $this->assertNotFalse($targetCommit);
        $this->assertNotFalse($sourceCommit);
        $this->assertNotFalse($finalize);
        $this->assertTrue($reserve < $targetBegin);
        $this->assertTrue($targetBegin < $write);
        $this->assertTrue($write < $targetCommit);
        $this->assertTrue($targetCommit < $sourceCommit);
        $this->assertTrue($sourceCommit < $finalize);
        $this->assertStringContainsString('The PostgreSQL import committed, but report/source finalization did not complete.', $source);
        $this->assertStringContainsString('Recovery report:', $source);
        $this->assertStringContainsString('The PostgreSQL commit outcome is uncertain.', $source);
        $this->assertStringContainsString('$targetCommitAttempted = true;', $source);
    }

    public function test_report_finalization_uses_atomic_no_overwrite_link_and_preserves_temp_file_on_conflict(): void
    {
        $temporaryPath = sys_get_temp_dir().'/legacy-report-'.bin2hex(random_bytes(8)).'.tmp';
        $finalPath = sys_get_temp_dir().'/legacy-report-'.bin2hex(random_bytes(8)).'.json';
        file_put_contents($temporaryPath, '{"safe":true}');

        try {
            $command = new ImportLegacyFinanceData;
            $method = new \\ReflectionMethod($command, 'finalizePrivateReport');
            $method->invoke($command, $temporaryPath, $finalPath);

            $this->assertFileExists($finalPath);
            $this->assertFileDoesNotExist($temporaryPath);
            $this->assertSame('{"safe":true}', file_get_contents($finalPath));

            file_put_contents($temporaryPath, '{"recovery":true}');

            try {
                $method->invoke($command, $temporaryPath, $finalPath);
                $this->fail('An existing report must never be overwritten.');
            } catch (\\ReflectionException $exception) {
                throw $exception;
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('without overwriting', $exception->getMessage());
            }

            $this->assertFileExists($temporaryPath);
            $this->assertSame('{"safe":true}', file_get_contents($finalPath));
        } finally {
            @unlink($temporaryPath);
            @unlink($finalPath);
        }
    }
}
