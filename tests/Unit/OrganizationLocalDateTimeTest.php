<?php

namespace Tests\Unit;

use App\Modules\SalesCrm\OrganizationLocalDateTime;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class OrganizationLocalDateTimeTest extends TestCase
{
    #[Test]
    public function it_resolves_a_normal_wall_time_using_the_organization_timezone(): void
    {
        $this->assertSame(
            '2026-01-15T08:30:00+00:00',
            OrganizationLocalDateTime::toUtc('2026-01-15T09:30', 'Europe/Warsaw'),
        );
    }

    #[Test]
    public function it_rejects_a_nonexistent_wall_time_during_spring_forward(): void
    {
        $this->expectException(ValidationException::class);

        OrganizationLocalDateTime::toUtc('2026-03-29T02:30', 'Europe/Warsaw');
    }

    #[Test]
    public function it_rejects_an_ambiguous_wall_time_during_fall_back(): void
    {
        $this->expectException(ValidationException::class);

        OrganizationLocalDateTime::toUtc('2026-10-25T02:30', 'Europe/Warsaw');
    }

    #[Test]
    public function it_uses_the_summer_offset_for_a_normal_summer_wall_time(): void
    {
        $this->assertSame(
            '2026-07-01T07:30:00+00:00',
            OrganizationLocalDateTime::toUtc('2026-07-01T09:30', 'Europe/Warsaw'),
        );
    }

    #[Test]
    public function it_preserves_an_explicit_offset_instant_and_normalizes_it_to_utc(): void
    {
        $this->assertSame(
            '2026-07-01T07:30:00+00:00',
            OrganizationLocalDateTime::toUtc('2026-07-01T09:30:00+02:00', 'Europe/Warsaw'),
        );
    }

    #[Test]
    public function it_resolves_non_warsaw_wall_times_and_local_dates(): void
    {
        $this->assertSame(
            '2026-09-11T17:00:00+00:00',
            OrganizationLocalDateTime::toUtc('2026-09-11T10:00', 'America/Los_Angeles'),
        );
        $this->assertSame(
            '2026-09-11T07:00:00+00:00',
            OrganizationLocalDateTime::toUtc('2026-09-11', 'America/Los_Angeles'),
        );
    }

    #[Test]

    public function it_rejects_nonexistent_and_ambiguous_wall_times_in_non_warsaw_zones(): void
    {
        try {
            OrganizationLocalDateTime::toUtc('2026-03-08T02:30', 'America/Los_Angeles');
            $this->fail('A spring-forward gap must be rejected.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }

        $this->expectException(ValidationException::class);
        OrganizationLocalDateTime::toUtc('2026-11-01T01:30', 'America/Los_Angeles');
    }

}
