<?php

namespace App\Console\Commands;

use App\Domain\Affiliate\CtaAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class AuditAffiliateCtas extends Command
{
    protected $signature = 'affiliate:cta-audit {directory : New absolute directory outside public/}';

    protected $description = 'Read-only full-library CTA inventory and anonymous rendered-component audit';

    public function handle(CtaAudit $audit): int
    {
        $directory = $this->argument('directory');
        if (! str_starts_with($directory, '/') || str_contains($directory, '..') || str_starts_with($directory, public_path()) || file_exists($directory)) {
            $this->error('Use a new absolute report directory outside public/.');

            return self::FAILURE;
        }
        $data = $audit->inspect();
        File::makeDirectory($directory, 0750, true);
        file_put_contents($directory.'/audit.json', json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $file = fopen($directory.'/audit.csv', 'w');
        fwrite($file, "\xEF\xBB\xBF");
        $columns = ['priority', 'name', 'productId', 'brand', 'model', 'requiredVariant', 'affiliateUrl', 'extractedAsin', 'trackingIds', 'verificationStatus', 'ownerExactMatchApproval', 'explicitHold', 'holdStatus', 'expectedActive', 'actualStatus', 'observations', 'inactiveReasons', 'holdCause', 'priorCatalogDestination', 'sharedAsinProducts', 'classifications', 'approvedAlternatives', 'alternatives', 'recommendedAction', 'ownerConfirmationRequired', 'adminUrl'];
        fputcsv($file, $columns, ',', '"', '');
        foreach ($data['products'] as $row) {
            fputcsv($file, array_map(function ($key) use ($row) {
                $v = $row[$key];
                if (is_array($v)) {
                    $v = json_encode($v, JSON_UNESCAPED_SLASHES);
                } elseif (is_bool($v)) {
                    $v = $v ? 'YES' : 'NO';
                }

                return is_string($v) && preg_match('/^[=+@-]/', $v) ? "'".$v : $v;
            }, $columns), ',', '"', '');
        }
        fclose($file);
        file_put_contents($directory.'/audit.html', view('admin.reports.cta-audit', ['audit' => $data])->render());
        $this->line(json_encode($data['summary'], JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
