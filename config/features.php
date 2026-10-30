<?php

/*
 | Feature flag per profil deployment (plan bagian 3).
 |
 | Pemakaian di kode:
 |   if (Feature::enabled('qris_proof')) { ... }
 |
 | Jangan membaca env('FEATURE_*') langsung di controller/service; selalu
 | lewat Feature agar nilai tetap konsisten saat config di-cache.
 */
return [
    'customer_web' => (bool) env('FEATURE_CUSTOMER_WEB', true),
    'datamining' => (bool) env('FEATURE_DATAMINING', true),
    'prophet' => (bool) env('FEATURE_PYTHON_PROPHET', true),
    'qris_proof' => (bool) env('FEATURE_QRIS_PROOF', true),
    'receipt_whatsapp' => (bool) env('FEATURE_RECEIPT_WHATSAPP', true),
];
