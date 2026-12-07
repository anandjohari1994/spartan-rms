<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\RecruitmentMailer;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class RecruitmentMailerTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_profile_keeps_its_password_and_admin_account_without_cross_user_leaks(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole(['Super Admin', 'HR Executive']);
        $first = User::factory()->create(['is_active' => true, 'email' => 'first.hr@example.test']);
        $second = User::factory()->create(['is_active' => true, 'email' => 'second.hr@example.test']);
        $first->assignRole('HR Executive');
        $second->assignRole('HR Executive');
        $captured = [];
        Mail::extend('smtp', function ($settings) use (&$captured) {
            $captured[] = $settings;

            return new ArrayTransport;
        });
        $service = app(RecruitmentMailer::class);
        foreach (['invitation', 'careers', 'hr'] as $profile) {
            $original = [
                'transport' => 'smtp', 'host' => $profile.'.smtp.example.test', 'port' => 465,
                'scheme' => 'smtps', 'username' => $profile.'@example.test', 'password' => 'test-only-'.$profile,
                'timeout' => 30, 'local_domain' => 'example.test',
                'from' => ['address' => $profile.'@example.test', 'name' => 'Recruitment Team'],
            ];
            config(["mail.mailers.{$profile}" => $original]);
            $adminMailer = $service->forUser($admin, $profile);
            foreach ([$first, $second] as $actor) {
                $mailer = $service->forUser($actor, $profile);
                $this->assertSame($actor->email, end($captured)['username']);
                foreach (['password', 'host', 'port', 'scheme', 'timeout', 'local_domain'] as $key) {
                    $this->assertSame($original[$key], end($captured)[$key]);
                }
                $mailer->raw('Test message', fn ($mail) => $mail->to('candidate@example.test')->subject('Test'));
                $message = $mailer->getSymfonyTransport()->messages()->last()->getOriginalMessage();
                $this->assertSame($actor->email, $message->getFrom()[0]->getAddress());
                $this->assertSame('Recruitment Team', $message->getFrom()[0]->getName());
                $this->assertSame($original, config("mail.mailers.{$profile}"));
                $this->assertSame($adminMailer, $service->forUser($admin, $profile));
            }
            $adminMailer->raw('Admin message', fn ($mail) => $mail->to('candidate@example.test')->subject('Test'));
            $this->assertSame($original['from']['address'], $adminMailer->getSymfonyTransport()->messages()->last()->getOriginalMessage()->getFrom()[0]->getAddress());
        }
        $this->assertCount(9, $captured);
        foreach ([0 => 'invitation', 3 => 'careers', 6 => 'hr'] as $index => $profile) {
            $this->assertSame($profile.'@example.test', $captured[$index]['username']);
        }
        $first->email = "invalid\r\nBcc: stranger@example.test";
        $this->expectException(ValidationException::class);
        $service->forUser($first, 'invitation');
    }
}
