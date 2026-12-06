<?php

namespace App\Audit;

use BackedEnum;
use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;

/**
 * One field an audit definition records: its column (or name, for a List), the label people read and how its
 * values are kept and shown.
 */
final readonly class AuditField
{
    /**
     * @param  class-string<BackedEnum>|null  $enum  for Enum fields
     * @param  (Closure(list<int>): array<int, string>)|null  $names  for Reference fields: names by id, in one query
     */
    public function __construct(
        public string $name,
        public string $label,
        public AuditFieldType $type,
        public ?string $enum = null,
        public ?Closure $names = null,
    ) {}

    public function isPrivate(): bool
    {
        return $this->type === AuditFieldType::Private;
    }

    /**
     * The value as it is kept in the entry. Dates become "2026-12-06" and moments ISO 8601 in UTC, whether the
     * model holds them as objects or as the database's text; enums become their value.
     */
    public function storable(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        return match ($this->type) {
            AuditFieldType::Date => $value instanceof DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10),
            AuditFieldType::DateTime => CarbonImmutable::parse($value instanceof DateTimeInterface ? $value : (string) $value, 'UTC')->utc()->format(DATE_ATOM),
            AuditFieldType::Boolean => (bool) $value,
            default => $value,
        };
    }
}
