<?php

namespace Tests\Feature;

use App\Http\Controllers\ClientAppointmentController;
use App\Models\BookingPayment;
use Tests\TestCase;

class ClientAppointmentConsentStatusTest extends TestCase
{
    public function test_custom_aba_service_slug_requires_consent_and_reports_submission(): void
    {
        $appointment = new BookingPayment();
        $appointment->forceFill(['id' => 17, 'service_id' => 'aba-therapy']);
        $controller = new ClientAppointmentController();
        $method = new \ReflectionMethod($controller, 'consentStatus');
        $method->setAccessible(true);

        $this->assertSame('pending', $method->invoke($controller, $appointment, collect(), [
            'aba-therapy' => 'ABA Therapy',
        ]));
        $this->assertSame('submitted', $method->invoke($controller, $appointment, collect([17]), [
            'aba-therapy' => 'ABA Therapy',
        ]));
    }

    public function test_assessment_does_not_require_consent(): void
    {
        $appointment = new BookingPayment();
        $appointment->forceFill(['id' => 18, 'service_id' => 'assessment-consultation']);
        $controller = new ClientAppointmentController();
        $method = new \ReflectionMethod($controller, 'consentStatus');
        $method->setAccessible(true);

        $this->assertSame('not_required', $method->invoke($controller, $appointment, collect(), [
            'assessment-consultation' => 'Assessment & Consultation',
        ]));
    }
}
