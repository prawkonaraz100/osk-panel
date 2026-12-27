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

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class, 'student_id', 'id');
    }

    /** @return BelongsTo<OrganizationMembership, $this> */
    public function ownerMembership(): BelongsTo
    {
        return $this->belongsTo(OrganizationMembership::class, 'owner_membership_id', 'id');
    }
}
