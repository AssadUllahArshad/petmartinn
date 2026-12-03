<?php

namespace App\Domain\Affiliate;

class AffiliateCsv
{
    public function parse(string $text): array
    {
        if (strlen($text) > 250000) {
            throw new \InvalidArgumentException('Import is limited to 250 KB.');
        }
        $rows = [];
        $row = [];
        $cell = '';
        $quoted = false;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            if ($c === '"') {
                if ($quoted && ($text[$i + 1] ?? '') === '"') {
                    $cell .= '"';
                    $i++;
                } elseif ($quoted || $cell === '') {
                    $quoted = ! $quoted;
                } else {
                    throw new \InvalidArgumentException('Malformed CSV quote.');
                }
            } elseif (! $quoted && $c === ',') {
                $row[] = $cell;
                $cell = '';
            } elseif (! $quoted && ($c === "\n" || $c === "\r")) {
                if ($c === "\r" && ($text[$i + 1] ?? '') === "\n") {
                    $i++;
                }$row[] = $cell;
                if (count(array_filter($row, fn ($v) => $v !== ''))) {
                    $rows[] = $row;
                }$row = [];
                $cell = '';
            } else {
                $cell .= $c;
            }
        }
        if ($quoted) {
            throw new \InvalidArgumentException('Unclosed CSV quote.');
        }if ($cell !== '' || $row) {
            $row[] = $cell;
            $rows[] = $row;
        }
        $headers = array_map(fn ($v) => preg_replace('/^\xEF\xBB\xBF/', '', $v), array_shift($rows) ?? []);
        if (! in_array('productId', $headers, true) || ! in_array('affiliateUrl', $headers, true) || count(array_unique($headers)) !== count($headers)) {
            throw new \InvalidArgumentException('CSV needs unique productId and affiliateUrl headers.');
        }
        if (count($rows) < 1 || count($rows) > 200) {
            throw new \InvalidArgumentException('Import between 1 and 200 rows.');
        }

        return array_map(function ($values) use ($headers) {
            if (count($values) !== count($headers)) {
                throw new \InvalidArgumentException('Wrong CSV column count.');
            }

            return array_combine($headers, $values);
        }, $rows);
    }

    public function preview(string $text, array $products, AffiliateService $service): array
    {
        $indexed = collect($products)->keyBy('id');
        $result = [];
        $seen = [];
        foreach ($this->parse($text) as $row) {
            $id = $row['productId'];
            if (isset($seen[$id]) || ! isset($indexed[$id])) {
                throw new \InvalidArgumentException('Duplicate or unknown product ID.');
            }$seen[$id] = true;
            $p = $indexed[$id];
            foreach (['disabled', 'matchConfirmed', 'replacementApproved', 'trackingChangeApproved'] as $key) {
                if (isset($row[$key]) && ! in_array($row[$key], ['true', 'false'], true)) {
                    throw new \InvalidArgumentException($key.' must be true or false.');
                }
            }
            $entry = $service->validateEntry(['merchant' => $row['merchant'] ?? $p['merchant'], 'amazonAsin' => $row['amazonAsin'] ?? $p['amazonAsin'], 'affiliateUrl' => $row['affiliateUrl'], 'buttonText' => $row['buttonText'] ?? $p['buttonText'], 'disabled' => isset($row['disabled']) ? $row['disabled'] === 'true' : $p['disabled'], 'matchConfirmed' => ($row['matchConfirmed'] ?? '') === 'true', 'expectedUpdatedAt' => $p['updatedAt'], 'replacementApproved' => ($row['replacementApproved'] ?? '') === 'true', 'trackingChangeApproved' => ($row['trackingChangeApproved'] ?? '') === 'true']);
            $result[] = ['productId' => $id, 'entry' => $entry];
        }

        return $result;
    }

    public function export(array $rows): string
    {
        $stream = fopen('php://temp', 'w+');
        $keys = ['productId', 'affiliateUrl', 'merchant', 'amazonAsin', 'buttonText', 'disabled', 'expectedUpdatedAt'];
        fputcsv($stream, $keys, ',', '"', '', "\r\n");
        foreach ($rows as $row) {
            $values = [$row['id'], $row['affiliateUrl'], $row['merchant'], $row['amazonAsin'], $row['buttonText'], $row['disabled'] ? 'true' : 'false', $row['updatedAt']];
            fputcsv($stream, $values, ',', '"', '', "\r\n");
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }
}
