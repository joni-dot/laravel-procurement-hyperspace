<?php

namespace App\Audit;

use App\Models\User;

/**
 * Who made a change: a person working in the company, the platform (the people who run the service, acting on
 * the company from the platform pages) or the system (timed jobs and other work nobody started by hand).
 */
final readonly class AuditActor
{
    public const string USER = 'user';

    public const string PLATFORM = 'platform';

    public const string SYSTEM = 'system';

    private function __construct(
        public string $type,
        public ?int $userId,
    ) {}

    public static function user(User $user): self
    {
        return new self(self::USER, $user->id);
    }

    /**
     * A platform admin acting on a company from the platform pages. The company sees "Platform", not who.
     */
    public static function platform(User $platformAdmin): self
    {
        return new self(self::PLATFORM, $platformAdmin->id);
    }

    public static function system(): self
    {
        return new self(self::SYSTEM, null);
    }
}
