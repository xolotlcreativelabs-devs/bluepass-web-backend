<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\AdminInvitationSecurity;
use InvalidArgumentException;
use Tests\TestCase;

final class AdminInvitationSecurityTest extends TestCase
{
    public function test_tokens_have_expected_format_and_are_unique(): void
    {
        $tokens = [];

        for ($i = 0; $i < 100; $i++) {
            $token = AdminInvitationSecurity::generateToken();

            $this->assertSame(64, strlen($token));
            $this->assertTrue(
                AdminInvitationSecurity::validToken($token)
            );

            $tokens[] = $token;
        }

        $this->assertCount(100, array_unique($tokens));
    }

    public function test_token_hash_is_not_the_original_token(): void
    {
        $token = AdminInvitationSecurity::generateToken();
        $hash = AdminInvitationSecurity::tokenHash($token);

        $this->assertNotSame($token, $hash);

        $this->assertTrue(
            AdminInvitationSecurity::matchesToken($token, $hash)
        );

        $this->assertFalse(
            AdminInvitationSecurity::matchesToken(
                AdminInvitationSecurity::generateToken(),
                $hash
            )
        );
    }

    public function test_invalid_tokens_are_rejected(): void
    {
        foreach ([
            null,
            [],
            123,
            '',
            'invalid',
            str_repeat('a', 63),
            str_repeat('a', 65),
            str_repeat('g', 64),
        ] as $token) {
            $this->assertFalse(
                AdminInvitationSecurity::validToken($token)
            );
        }
    }

    public function test_email_normalization(): void
    {
        $this->assertSame(
            'admin@example.com',
            AdminInvitationSecurity::normalizeEmail(
                ' Admin@Example.com '
            )
        );

        foreach ([null, [], '', 'invalid', "a\n@example.com"] as $email) {
            $this->assertNull(
                AdminInvitationSecurity::normalizeEmail($email)
            );
        }
    }

    public function test_only_active_admin_profiles_are_authorized(): void
    {
        $profile = [
            'authSubject' => 'admin-test',
            'role' => 'admin',
            'status' => 'active',
        ];

        $this->assertTrue(
            AdminInvitationSecurity::activeAdmin(
                'admin-test',
                $profile
            )
        );

        foreach (['customer', 'seller', 'staff'] as $role) {
            $this->assertFalse(
                AdminInvitationSecurity::activeAdmin(
                    'admin-test',
                    array_replace($profile, ['role' => $role])
                )
            );
        }

        foreach (['suspended', 'inactive', 'deletion_pending'] as $status) {
            $this->assertFalse(
                AdminInvitationSecurity::activeAdmin(
                    'admin-test',
                    array_replace($profile, ['status' => $status])
                )
            );
        }

        $this->assertFalse(
            AdminInvitationSecurity::activeAdmin(
                'different-user',
                $profile
            )
        );
    }

    public function test_registration_url_uses_fragment(): void
    {
        config([
            'bluepass_admin_invitations.registration_url' =>
                'https://example.com/admin/register',
        ]);

        $token = AdminInvitationSecurity::generateToken();

        $this->assertSame(
            'https://example.com/admin/register#token=' . $token,
            AdminInvitationSecurity::registrationUrl($token)
        );
    }

    public function test_insecure_registration_url_is_rejected(): void
    {
        config([
            'bluepass_admin_invitations.registration_url' =>
                'http://example.com/admin/register',
        ]);

        $this->expectException(InvalidArgumentException::class);

        AdminInvitationSecurity::registrationUrl(
            AdminInvitationSecurity::generateToken()
        );
    }

    public function test_feature_is_disabled_by_default(): void
    {
        $this->assertFalse(
            (bool) config('bluepass_admin_invitations.enabled')
        );
    }
}
