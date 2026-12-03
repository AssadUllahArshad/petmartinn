<?php

return [
    'store' => env('PETSMARTINN_EVIDENCE_STORE'),
    'originals' => env('PETSMARTINN_EVIDENCE_ROOT'),
    'approved_merchant_hosts' => env('PETSMARTINN_APPROVED_MERCHANT_HOSTS', '[]'),
    'workflow_mode' => 'LOCAL_DEVELOPMENT_COMPLETION',
];
