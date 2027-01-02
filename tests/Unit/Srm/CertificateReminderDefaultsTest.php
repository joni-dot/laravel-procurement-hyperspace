<?php

namespace Tests\Unit\Srm;

use App\Modules\Srm\Suppliers\CertificateFields;
use PHPUnit\Framework\TestCase;

/**
 * The Add certificate dialog fills in a new certificate's reminder days itself, and a certificate added through the
 * API gets the same ones, so the days stand in both places.
 */
class CertificateReminderDefaultsTest extends TestCase
{
    public function test_the_api_and_the_add_certificate_dialog_start_with_the_same_reminder_days()
    {
        $dialog = (string) file_get_contents(__DIR__.'/../../../resources/js/components/srm/certificates/CertificateDialog.vue');

        $this->assertSame(1, preg_match('/^const DEFAULT_REMINDER_DAYS = (\[[\d, ]+\]);$/m', $dialog, $match));
        $this->assertSame(CertificateFields::DEFAULT_REMINDER_DAYS, json_decode($match[1]));
    }
}
