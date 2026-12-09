<?php

namespace Tests\Feature\Datamining;

use App\Filament\Actions\DataminingRunAction;
use Tests\TestCase;

class DataminingRunActionTest extends TestCase
{
    public function test_action_exposes_a_livewire_loading_state_for_the_synchronous_run(): void
    {
        $action = DataminingRunAction::make(
            'association',
            'Buat Asosiasi',
        );

        $footer = (string) $action->getModalContentFooter();

        $this->assertStringContainsString('wire:loading.delay', $footer);
        $this->assertStringContainsString('Data mining sedang berjalan', $footer);
        $this->assertStringContainsString('2–4 detik', $footer);
    }
}
