<?php

namespace App\Modules\IdentityTenant\Models;

use App\Modules\StudentsCourses\Models\Student;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class OrganizationMembership extends Model
{
    protected $table = 'organization_memberships';

    protected $primaryKey = 'id';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = true;

    protected $guarded = [];

    public function ownedStudents(): HasMany
    {
        return $this->hasMany(Student::class, 'owner_membership_id', 'id')
            ->where('students.organization_id', $this->organization_id);
    }
}
