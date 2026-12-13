<?php

namespace App\Audit;

use App\Models\ApiClient;
use App\Models\User;

/**
 * Who made a change: a person working in the company, the platform (the people who run the service, acting on
 * the company from the platform pages), another system through the API (an API client of the company), a person
 * who was invited and declined (never named: they never joined), or the system (timed jobs and other work nobody
 * started by hand).
 */
final readonly class AuditActor
{
    public const string USER = 'user';

    public const string PLATFORM = 'platform';

    public const string API_CLIENT = 'api_client';

    public const string INVITED_PERSON = 'invited_person';

    public const string SYSTEM = 'system';

    private function __construct(
        public string $type,
        public ?int $userId,
        public ?string $apiClientId = null,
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

    /**
     * Another system, changing the company's records through the API. Its client id is a UUID.
     */
    public static function apiClient(ApiClient $client): self
    {
        return new self(self::API_CLIENT, null, $client->id);
    }

    /**
     * Someone acting on their own invitation before joining (declining it). Their id is not kept: the company
     * never saw their account, and naming them would show its name, and so that the address has an account.
     */
    public static function invitedPerson(): self
    {
        return new self(self::INVITED_PERSON, null);
    }

    public static function system(): self
    {
        return new self(self::SYSTEM, null);
    }
}
