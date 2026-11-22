<?php

namespace Tests\Feature;

use App\Models\Otp;
use App\Services\OtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OtpSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            '*' => Http::response(['sent' => 'true'], 200),
        ]);
    }

    public function test_first_send_creates_one_hashed_otp(): void
    {
        app(OtpService::class)->send('+963912345678');

        $this->assertDatabaseCount('otps', 1);
        $this->assertDatabaseHas('otps', ['phone' => '+963912345678']);

        $otp = Otp::where('phone', '+963912345678')->firstOrFail();
        $this->assertNotSame('123456', $otp->code);
        $this->assertMatchesRegularExpression('/^\$2/', $otp->code);
        $this->assertTrue(Hash::needsRehash($otp->code) === false);
    }

    public function test_resend_replaces_the_only_active_otp(): void
    {
        app(OtpService::class)->send('+963912345678');

        $first = Otp::where('phone', '+963912345678')->firstOrFail();
        $firstHash = $first->code;

        $this->travel(61)->seconds();
        app(OtpService::class)->resend('+963912345678');

        $this->assertDatabaseCount('otps', 1);

        $latest = Otp::where('phone', '+963912345678')->firstOrFail();
        $this->assertNotSame($firstHash, $latest->code);
    }

    public function test_verify_accepts_the_current_hash_and_consumes_it(): void
    {
        Otp::create([
            'phone' => '+963912345678',
            'code' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(5),
        ]);

        app(OtpService::class)->verify('+963912345678', '123456');

        $this->assertDatabaseMissing('otps', ['phone' => '+963912345678']);
    }

    public function test_old_code_is_rejected_after_resend(): void
    {
        $phone = '+963912345678';

        Otp::create([
            'phone' => $phone,
            'code' => Hash::make('654321'),
            'expires_at' => now()->addMinutes(5),
        ]);

        $this->expectException(ValidationException::class);

        app(OtpService::class)->verify($phone, '123456');
    }

    public function test_expired_code_is_removed_and_rejected(): void
    {
        $phone = '+963912345678';

        Otp::create([
            'phone' => $phone,
            'code' => Hash::make('123456'),
            'expires_at' => now()->subMinute(),
        ]);

        try {
            app(OtpService::class)->verify($phone, '123456');
            $this->fail('Expired OTP was accepted.');
        } catch (ValidationException $exception) {
            $this->assertSame(['OTP has expired.'], $exception->errors()['code']);
        }

        $this->assertDatabaseMissing('otps', ['phone' => $phone]);
    }

    public function test_code_cannot_be_reused_after_successful_verification(): void
    {
        $phone = '+963912345678';

        Otp::create([
            'phone' => $phone,
            'code' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(5),
        ]);

        app(OtpService::class)->verify($phone, '123456');

        $this->expectException(ValidationException::class);
        app(OtpService::class)->verify($phone, '123456');
    }

    public function test_verification_for_missing_phone_is_rejected(): void
    {
        $this->expectException(ValidationException::class);

        app(OtpService::class)->verify('+963912345678', '123456');
    }

    public function test_consecutive_sends_use_the_same_row_and_enforce_cooldown(): void
    {
        app(OtpService::class)->send('+963912345678');
        $this->assertDatabaseCount('otps', 1);

        try {
            app(OtpService::class)->send('+963912345678');
            $this->fail('A duplicate send within cooldown was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('phone', $exception->errors());
        }

        $this->assertDatabaseCount('otps', 1);
    }

    public function test_phone_is_unique_at_database_level(): void
    {
        Otp::create([
            'phone' => '+963912345678',
            'code' => Hash::make('123456'),
            'expires_at' => now()->addMinutes(5),
        ]);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);

        Otp::create([
            'phone' => '+963912345678',
            'code' => Hash::make('654321'),
            'expires_at' => now()->addMinutes(5),
        ]);
    }
}
