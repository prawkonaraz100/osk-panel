<?php

namespace App\Modules\StudentsCourses\Models;

use App\Modules\IdentityTenant\Models\OrganizationMembership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class Student extends Model
{
    protected $table = 'students';

    protected $primaryKey = 'id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = true;

    protected $guarded = [];

    /** @return BelongsTo<OrganizationMembership, $this> */
    public function ownerMembership(): BelongsTo
    {
        return $this->belongsTo(OrganizationMembership::class, 'owner_membership_id', 'id');
    }

    /** @return HasMany<CourseEnrollment, $this> */
    public function courseEnrollments(): HasMany
    {
        return $this->hasMany(CourseEnrollment::class, 'student_id', 'id');
    }
}
