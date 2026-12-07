<?php

/*
 | Feature flag per profil deployment (plan bagian 3).
 |
 | Flag di sini hanya kill switch server. Syarat utama tetap capability
 | profil (config/profiles.php); flag tidak boleh menyalakan fitur yang
 | dipotong profil. Pemetaan flag -> capability ada di App\Support\Feature:
 |
 |   customer_web      -> customer_web
 |   customer_api      -> customer_api
 |   qris_proof        -> qris_proof
 |   receipt_whatsapp  -> receipt (hanya link/share WhatsApp)
 |   datamining        -> datamining_run
 |   exports           -> exports
 |
 | Default true adalah fail-safe server: fitur tetap aktif kecuali env
 | mematikannya. Android tetap terpotong karena capability profilnya false.
 | Jangan menambah key di sini tanpa mapping capability di Feature.
 |
 | Pemakaian di kode:
 |   if (Feature::enabled('qris_proof')) { ... }
 |
 | Jangan membaca env('FEATURE_*') langsung di controller/service; selalu
 | lewat Feature agar nilai tetap konsisten saat config di-cache.
 */
return [
    'customer_web' => (bool) env('FEATURE_CUSTOMER_WEB', true),
    'customer_api' => (bool) env('FEATURE_CUSTOMER_API', true),
    'qris_proof' => (bool) env('FEATURE_QRIS_PROOF', true),
    'receipt_whatsapp' => (bool) env('FEATURE_RECEIPT_WHATSAPP', true),
    'datamining' => (bool) env('FEATURE_DATAMINING', true),
    'exports' => (bool) env('FEATURE_EXPORTS', true),
];
