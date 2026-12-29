<?php

namespace Zupolgec\BloodPdf\Commands;

use Illuminate\Console\Command;
use Zupolgec\BloodPdf\Exceptions\BloodPdfException;
use Zupolgec\BloodPdf\Runtime;

class InstallCommand extends Command
{
    protected $signature = 'bloodpdf:install {--force : Download it again even if it is already there}';

    protected $description = 'Download the official BloodPDF binary and verify its checksum';

    public function handle(Runtime $runtime): int
    {
        try {
            if ($runtime->isInstalled() && ! $this->option('force')) {
                $this->info("BloodPDF {$runtime->version()} is already installed.");

                return self::SUCCESS;
            }

            $runtime->install();
        } catch (BloodPdfException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("BloodPDF {$runtime->version()} installed in {$runtime->installedBinary()}");

        return self::SUCCESS;
    }
}
