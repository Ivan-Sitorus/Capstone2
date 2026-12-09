<?php

namespace Tests\Feature\Datamining;

use App\Profiles\Profile;
use App\Services\DataMiningFingerprint;
use App\Services\DataMiningRunner;
use App\Support\DataminingCacheKey;
use App\Support\DataminingPayload;
use App\Support\DataminingSelection;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\Feature\Datamining\Fixtures\SeedsDataminingOrders;
use Tests\TestCase;

class DataminingCacheKeyTest extends TestCase
{
    use RefreshDatabase;
    use SeedsDataminingOrders;

    protected function setUp(): void
    {
        parent::setUp();

        DataminingPayload::flush();
        Cache::flush();
        config(['profiles.active' => Profile::Vps->value]);
    }

    protected function tearDown(): void
    {
        DataminingPayload::flush();

        parent::tearDown();
    }

    public function test_same_selection_produces_the_same_key_regardless_of_input_order(): void
    {
        $first = $this->key(
            selection: DataminingSelection::fromInput([3, 1], null, 7),
        );
        $second = $this->key(
            selection: DataminingSelection::fromInput([1, 3], null, 7),
        );

        $this->assertSame($first->toString(), $second->toString());
        $this->assertSame('3a', $first->codeVersion);
        $this->assertSame('vps', $first->profile);
    }

    public function test_profile_is_part_of_the_cache_key(): void
    {
        $runner = app(DataMiningRunner::class);

        config(['profiles.active' => Profile::Vps->value]);
        $vps = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');

        config(['profiles.active' => Profile::Vercel->value]);
        $vercel = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');

        config(['profiles.active' => Profile::Android->value]);
        $android = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');

        $this->assertNotSame($vps, $vercel);
        $this->assertNotSame($vps, $android);
        $this->assertNotSame($vercel, $android);
        $this->assertStringContainsString(':vps@', $vps);
        $this->assertStringContainsString(':vercel@', $vercel);
        $this->assertStringContainsString(':android@', $android);
        $this->assertStringEndsWith(':3a', $vps);
    }

    public function test_different_selection_produces_a_different_key(): void
    {
        $this->assertNotSame(
            $this->key(selection: DataminingSelection::fromInput([1, 2], null, 7))->toString(),
            $this->key(selection: DataminingSelection::fromInput([3], null, 7))->toString(),
        );
    }

    public function test_different_date_range_produces_a_different_key(): void
    {
        $this->assertNotSame(
            $this->key(dateFrom: '2026-01-01', dateTo: '2026-01-31')->toString(),
            $this->key(dateFrom: '2026-02-01', dateTo: '2026-02-28')->toString(),
        );
    }

    public function test_different_run_type_produces_a_different_key(): void
    {
        $this->assertNotSame(
            $this->key(type: 'prediction')->toString(),
            $this->key(type: 'clustering')->toString(),
        );
    }

    public function test_different_code_version_produces_a_different_key(): void
    {
        $this->assertNotSame(
            $this->key(codeVersion: '3a')->toString(),
            $this->key(codeVersion: '3b')->toString(),
        );
    }

    public function test_source_fingerprint_is_deterministic_and_hashed(): void
    {
        $fingerprints = app(DataMiningFingerprint::class);

        $first = $fingerprints->for('prediction');
        $second = $fingerprints->for('prediction');

        $this->assertSame($first, $second);
        $this->assertMatchesRegularExpression('/\Avps@[a-f0-9]{64}\z/', $first);
    }

    public function test_source_fingerprint_changes_when_source_data_changes(): void
    {
        $fingerprints = app(DataMiningFingerprint::class);
        $before = $fingerprints->for('prediction');

        DB::table('orders')->insert([
            'order_code' => 'ORD-'.Str::upper(Str::random(8)),
            'status' => 'completed',
            'order_type' => 'dine-in',
            'receipt_token' => (string) Str::uuid(),
            'total_amount' => 10000,
            'created_at' => '2026-01-01 10:00:00',
            'updated_at' => '2026-01-01 10:00:00',
        ]);

        $this->assertNotSame($before, $fingerprints->for('prediction'));
    }

    public function test_fingerprint_context_binds_profile_selection_date_and_version(): void
    {
        $fingerprints = app(DataMiningFingerprint::class);
        $selection = DataminingSelection::fromInput([3, 1], null, 7);

        $first = $fingerprints->for(
            'prediction',
            dateFrom: '2026-01-01',
            dateTo: '2026-01-31',
            selection: $selection,
            codeVersion: '3a',
        );
        $same = $fingerprints->for(
            'prediction',
            dateFrom: '2026-01-01',
            dateTo: '2026-01-31',
            selection: DataminingSelection::fromInput([1, 3], null, 7),
            codeVersion: '3a',
        );
        $differentSelection = $fingerprints->for(
            'prediction',
            dateFrom: '2026-01-01',
            dateTo: '2026-01-31',
            selection: DataminingSelection::fromInput([2], null, 7),
            codeVersion: '3a',
        );
        $differentVersion = $fingerprints->for(
            'prediction',
            dateFrom: '2026-01-01',
            dateTo: '2026-01-31',
            selection: $selection,
            codeVersion: '3b',
        );

        $this->assertSame($first, $same);
        $this->assertNotSame($first, $differentSelection);
        $this->assertNotSame($first, $differentVersion);

        config(['profiles.active' => Profile::Vercel->value]);

        $differentProfile = $fingerprints->for(
            'prediction',
            dateFrom: '2026-01-01',
            dateTo: '2026-01-31',
            selection: $selection,
            codeVersion: '3a',
        );

        $this->assertNotSame($first, $differentProfile);
    }

    public function test_cache_key_contains_no_secrets(): void
    {
        config([
            'datamining.api_key' => 'super-secret-api-key',
            'datamining.code_version' => '3a',
        ]);

        $fingerprint = app(DataMiningFingerprint::class)->for('prediction');
        $key = $this->key(fingerprint: $fingerprint);

        $serialized = $key->toString().'|'.$key->fingerprint.'|'.$fingerprint;

        $this->assertStringNotContainsString('super-secret-api-key', $serialized);
        $this->assertStringNotContainsString('api_key', $serialized);
        $this->assertStringNotContainsString('password', strtolower($serialized));
    }

    public function test_ttl_is_configured_per_profile(): void
    {
        $vps = $this->configForProfile('vps');
        $this->assertSame(3600, $vps['profiles']['vps']['cache_ttl']);
        $this->assertSame(3600, $vps['cache_ttl']);

        $vercel = $this->configForProfile('vercel');
        $this->assertSame(0, $vercel['profiles']['vercel']['cache_ttl']);
        $this->assertSame(0, $vercel['cache_ttl']);

        $android = $this->configForProfile('android');
        $this->assertSame(0, $android['profiles']['android']['cache_ttl']);
        $this->assertSame(0, $android['cache_ttl']);

        $overridden = $this->configForProfile('vps', [
            'DATAMINING_CACHE_TTL' => '120',
        ]);
        $this->assertSame(120, $overridden['profiles']['vps']['cache_ttl']);
        $this->assertSame(120, $overridden['cache_ttl']);
    }

    public function test_key_exposes_profile_ttl(): void
    {
        $this->assertSame(3600, $this->key(profile: Profile::Vps->value)->ttlSeconds());
        $this->assertSame(0, $this->key(profile: Profile::Vercel->value)->ttlSeconds());
        $this->assertSame(0, $this->key(profile: Profile::Android->value)->ttlSeconds());
    }

    public function test_cache_entries_do_not_cross_profiles(): void
    {
        $runner = app(DataMiningRunner::class);
        $payload = DataminingPayloadFixtures::menuPrediction();

        $vpsKey = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');
        Cache::put($vpsKey, $payload, 3600);

        config([
            'profiles.active' => Profile::Vercel->value,
            'datamining.cache_ttl' => 0,
        ]);

        $vercelKey = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');

        $this->assertNotSame($vpsKey, $vercelKey);
        $this->assertStringContainsString('vps@', $vpsKey);
        $this->assertStringContainsString('vercel@', $vercelKey);
        $this->assertNull(Cache::get($vercelKey));
        $this->assertSame($payload, Cache::get($vpsKey));
    }

    public function test_code_version_change_invalidates_previous_key(): void
    {
        $runner = app(DataMiningRunner::class);
        $payload = DataminingPayloadFixtures::menuPrediction();

        $oldKey = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');
        Cache::put($oldKey, $payload, 3600);

        config(['datamining.code_version' => '3b']);

        $newKey = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31');

        $this->assertNotSame($oldKey, $newKey);
        $this->assertStringContainsString(':3b', $newKey);
        $this->assertNull(Cache::get($newKey));
        $this->assertSame($payload, Cache::get($oldKey));
    }

    public function test_two_different_selections_do_not_share_a_cached_payload(): void
    {
        $this->seedDataminingOrders();

        $runner = app(DataMiningRunner::class);
        $firstSelection = DataminingSelection::fromInput([1], null, 7);
        $firstKey = $runner->cacheKey('prediction', '2026-01-01', '2026-01-31', $firstSelection);
        Cache::put($firstKey, DataminingPayloadFixtures::menuPrediction(), 3600);

        $firstRun = $runner->dispatch('prediction', '2026-01-01', '2026-01-31', $firstSelection);
        $this->assertSame('completed', $firstRun->status);

        Http::fake(fn () => Http::response([
            'status' => 'ok',
            'payload' => DataminingPayloadFixtures::menuPrediction(),
        ]));

        $secondSelection = DataminingSelection::none();
        $secondRun = $runner->dispatch('prediction', '2026-01-01', '2026-01-31', $secondSelection);

        $this->assertSame('completed', $secondRun->status);
        $this->assertNotNull($secondRun->payload);
        Http::assertSentCount(1);
        $this->assertNotSame(
            $firstKey,
            $runner->cacheKey('prediction', '2026-01-01', '2026-01-31', $secondSelection),
        );
    }

    /**
     * Cache array hidup di proses yang sama; instance baru mulai kosong.
     * Vercel memakai CACHE_STORE=array, jadi cache mining tidak boleh
     * diandalkan lintas request/cold start. Key tetap ter-scope profil agar
     * store persisten yang dipakai bersama tidak mencampur data antar profil.
     */
    public function test_array_cache_is_not_a_persistent_cross_request_store(): void
    {
        $first = new ArrayStore;
        $first->put('datamining:probe', 'value', 3600);

        $this->assertSame('value', $first->get('datamining:probe'));

        $second = new ArrayStore;

        $this->assertNull($second->get('datamining:probe'));
    }

    private function key(
        string $type = 'prediction',
        ?string $dateFrom = '2026-01-01',
        ?string $dateTo = '2026-01-31',
        ?DataminingSelection $selection = null,
        string $fingerprint = 'fp',
        string $codeVersion = '3a',
        ?string $profile = Profile::Vps->value,
    ): DataminingCacheKey {
        return new DataminingCacheKey(
            $type,
            $dateFrom,
            $dateTo,
            $selection ?? DataminingSelection::none(),
            $fingerprint,
            $codeVersion,
            $profile,
        );
    }

    /**
     * Muat file config langsung dengan environment yang dikontrol test,
     * sehingga TTL per profil bisa diverifikasi tanpa boot ulang.
     *
     * @param  array<string, string>  $overrides
     * @return array<string, mixed>
     */
    private function configForProfile(string $profile, array $overrides = []): array
    {
        $server = $_SERVER;
        $env = $_ENV;

        try {
            $_SERVER['APP_PROFILE'] = $profile;
            $_ENV['APP_PROFILE'] = $profile;

            foreach ($overrides as $key => $value) {
                $_SERVER[$key] = $value;
                $_ENV[$key] = $value;
            }

            return require base_path('config/datamining.php');
        } finally {
            $_SERVER = $server;
            $_ENV = $env;
        }
    }
}
