<?php

use App\Providers\AppServiceProvider;
use App\Providers\Filament\AdminPanelProvider;
use App\Providers\ProfileServiceProvider;

return [
    ProfileServiceProvider::class,
    AppServiceProvider::class,
    AdminPanelProvider::class,
];
