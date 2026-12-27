<?php

namespace App\Modules\StudentsCourses\Models;

use App\Modules\IdentityTenant\Models\OrganizationMembership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class CourseEnrollment extends Model
{
    protected $table = 'course_enrollments';

    protected $primaryKey = 'id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = true;

    protected $guarded = [];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id', 'id')
            ->where('students.organization_id', $this->organization_id);
    }

    public function ownerMembership(): BelongsTo
    {
        return $this->belongsTo(OrganizationMembership::class, 'owner_membership_id', 'id')
            ->where('organization_memberships.organization_id', $this->organization_id);
    }
}
