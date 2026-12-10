<?php

namespace Tests\Feature;

use App\Filament\Pages\PartnerOpeningsPage;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class PartnerOpeningsPageTest extends TestCase
{
    /** @var array<int, array{0: string, 1: array<string, mixed>}> */
    private array $posts = [];

    private bool $center = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withSession(['api_token' => 'T']);
        Http::fake(function (Request $r) {
            $path = explode('?', explode('/api/v1/', $r->url())[1])[0];
            if ($r->method() === 'POST') {
                $this->posts[] = [$path, $r->data()];

                return Http::response(['data' => ['id' => 'OK']], 201);
            }
            $page = fn (array $rows) => Http::response(['data' => $rows, 'last_page' => 1]);

            return match ($path) {
                'partner-stock-openings' => Http::response(['can_propose' => ! $this->center, 'data' => [[
                    'id' => 'P1', 'store_name' => 'Booth Mitra', 'organization_name' => 'Mitra', 'name' => 'Dimsum Ayam', 'sku' => 'AYAM', 'batch_code' => 'LAMA-1', 'expires_on' => '2027-03-01',
                    'quantity_packs' => 4, 'quantity_pieces' => 40, 'created_by_name' => 'Pimpinan', 'note' => 'freezer', 'status' => 'pending', 'version' => 1, 'can_review' => $this->center, 'can_cancel' => ! $this->center,
                ]]]),
                'stores' => $page([['id' => 'S1', 'name' => 'Booth Mitra', 'active' => true, 'organization_type' => 'partner', 'role' => 'partner_lead']]),
                'stores/S1/catalog' => $page([['id' => 'PR1', 'name' => 'Dimsum Ayam', 'sku' => 'AYAM', 'pack_size' => 10]]),
                default => $page([]),
            };
        });
    }

    public function test_partner_lead_proposes_with_the_api_fields(): void
    {
        $page = Livewire::test(PartnerOpeningsPage::class)->assertSee('Menunggu pusat')->assertSee('4 pack (40 biji)');
        $page->mountAction('propose_opening');
        foreach (['store_id' => 'S1', 'product_id' => 'PR1', 'batch_code' => ' LAMA-1 ', 'expires_on' => '2027-03-01', 'quantity_packs' => 4, 'note' => 'freezer'] as $key => $value) {
            $page->set("mountedActions.0.data.{$key}", $value);
        }
        $page->callMountedAction()->assertHasNoActionErrors();

        [$path, $body] = $this->posts[0];
        $this->assertSame('stores/S1/partner-stock-openings', $path);
        $this->assertSame(['operation_id', 'product_id', 'batch_code', 'expires_on', 'quantity_packs', 'note'], array_keys($body));
        $this->assertSame('LAMA-1', $body['batch_code']);
        $this->assertSame(4, $body['quantity_packs']);
    }

    public function test_center_approves_or_rejects_with_the_row_version(): void
    {
        $this->center = true;
        $page = Livewire::test(PartnerOpeningsPage::class)->assertDontSee('+ Ajukan Stok Awal');
        $page->mountAction(TestAction::make('approve')->table('P1'))->callMountedAction();
        $page->mountAction(TestAction::make('reject')->table('P1'))->set('mountedActions.0.data.note', 'Tidak sesuai')->callMountedAction();

        $this->assertSame(['partner-stock-openings/P1/approve', 'partner-stock-openings/P1/reject'], array_column($this->posts, 0));
        $this->assertSame(1, $this->posts[0][1]['version']);
        $this->assertSame('Tidak sesuai', $this->posts[1][1]['note']);
    }
}
