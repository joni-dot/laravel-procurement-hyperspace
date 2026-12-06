<?php

namespace Tests\Feature\Srm\Certificates;

use App\Modules\Srm\Enums\CertificateStatus;
use App\Modules\Srm\Models\Certificate;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;

/**
 * The status filter of the API's certificate list is SQL; the status a certificate shows is PHP. They must agree.
 */
class CertificateStatusFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_status_filter_finds_exactly_the_certificates_whose_status_is_that_value()
    {
        $soon = CertificateStatus::EXPIRING_SOON_DAYS;
        $certificates = collect([
            'no expiry' => null,
            'expired long ago' => today()->subYear(),
            'expired yesterday' => today()->subDay(),
            'expires today' => today(),
            'expires tomorrow' => today()->addDay(),
            'last day of expiring soon' => today()->addDays($soon - 1),
            'first day of valid' => today()->addDays($soon),
            'valid for long' => today()->addYear(),
        ])->map(fn ($expiresOn) => Certificate::factory()->create(['expires_on' => $expiresOn?->toDateString()]));

        foreach (CertificateStatus::cases() as $status) {
            $expected = $certificates
                ->filter(fn (Certificate $certificate) => $certificate->fresh()?->status() === $status)
                ->map(fn (Certificate $certificate) => $certificate->id)
                ->sort()->values()->all();

            $this->assertNotEmpty($expected, "Every status has a certificate in this test: {$status->value}");
            $this->assertSame(
                $expected,
                Certificate::query()->withStatus($status)->orderBy('id')->pluck('id')->all(),
                "The list filter and the status must agree for {$status->value}.",
            );
        }

        $this->assertSame(CertificateStatus::Expired, $certificates['expired yesterday']->fresh()?->status());
        $this->assertSame(CertificateStatus::ExpiringSoon, $certificates['expires today']->fresh()?->status());
        $this->assertSame(CertificateStatus::ExpiringSoon, $certificates['last day of expiring soon']->fresh()?->status());
        $this->assertSame(CertificateStatus::Valid, $certificates['first day of valid']->fresh()?->status());
        $this->assertSame(CertificateStatus::Valid, $certificates['no expiry']->fresh()?->status());
    }
}
