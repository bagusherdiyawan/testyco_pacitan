<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CashReportWebTest extends TestCase
{
    private function sessionData(): array
    {
        return ['api_token' => 'test-token', 'api_expires_at' => time() + 1000, 'api_user' => ['id' => 1, 'name' => 'Lead']];
    }

    public function test_requires_login_and_preserves_backend_denial_on_export(): void
    {
        $this->get('/app/organizations/O1/reports/cash-sales/export')->assertRedirect('/login');
        Http::fake(['*' => Http::response(['message' => 'Denied'], 403)]);
        $this->withSession($this->sessionData())->get('/app/organizations/O1/reports/cash-sales/export')->assertForbidden();
    }

    public function test_legacy_cash_report_url_redirects_to_filament_reports(): void
    {
        $this->withSession($this->sessionData())
            ->get('/app/organizations/O1/reports/cash-sales')
            ->assertRedirect('/reports?organization=O1');
        $this->withSession($this->sessionData())
            ->get('/app/organizations/O1/reports/commercial')
            ->assertRedirect('/reports?organization=O1&tab=commercial');
    }

    public function test_csv_proxy_keeps_private_attachment_and_does_not_reencode_bytes_or_copy_credentials(): void
    {
        $csv = "\xEF\xBB\xBFnumber,total\nPOS-1,12000\n";
        Http::fake(['*' => Http::response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Set-Cookie' => 'secret=not-for-browser'])]);
        $response = $this->withSession($this->sessionData())
            ->get('/app/organizations/O1/reports/cash-sales/export?from_day=2026-10-27&to_day=2026-10-28')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="cash-sales.csv"');
        $this->assertSame($csv, $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('not-for-browser', implode(',', $response->headers->all('set-cookie')));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/api/v1/organizations/O1/reports/cash-sales/export') && ! isset($r['organization_id']));
    }

    public function test_export_size_error_is_visible_and_wrong_media_type_is_not_a_download(): void
    {
        Http::fake(['*' => Http::sequence()->push(['errors' => ['period' => ['Persempit periode']]], 422)->push(['data' => []], 200, ['Content-Type' => 'application/json'])]);
        $this->withSession($this->sessionData())->get('/app/organizations/O1/reports/cash-sales/export')->assertSessionHasErrors('period');
        $this->withSession($this->sessionData())->get('/app/organizations/O1/reports/cash-sales/export')->assertStatus(503);
    }
}
