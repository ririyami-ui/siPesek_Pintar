<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ClassAgreement extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'class_id',
        'knowledge_weight',
        'practice_weight',
        'academic_weight',
        'attitude_weight',
        'agreements',
    ];

    /**
     * Satu sumber bobot untuk kelas.
     *
     * Utamakan kesepakatan milik user yang sedang login (agar tampilan dan
     * perhitungan memakai bobot yang sama), lalu jatuh ke kesepakatan terbaru
     * pada kelas tersebut.
     */
    public static function resolveForClass($classId, $userId = null)
    {
        if (!$classId) {
            return null;
        }

        if ($userId) {
            $agreement = static::where('class_id', $classId)
                ->where('user_id', $userId)
                ->first();

            if ($agreement) {
                return $agreement;
            }
        }

        return static::where('class_id', $classId)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();
    }

    public function class()
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
