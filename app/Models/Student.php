<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Student extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'code', 'nis', 'nisn', 'name', 'gender',
        'birth_place', 'birth_date', 'address', 'absen',
        'class_id', 'created_by', 'user_id', 'auth_user_id',
    ];

    protected $appends = ['photo_url'];

    /**
     * Peta nama file foto per request (nisn => ekstensi). Dipakai agar daftar
     * siswa tidak melakukan file_exists hingga 4x untuk setiap baris.
     *
     * @var array<string, string>|null
     */
    private static ?array $photoFileMap = null;

    public function getPhotoUrlAttribute(): ?string
    {
        if (self::$photoFileMap === null) {
            self::$photoFileMap = self::buildPhotoFileMap();
        }

        $extension = $this->nisn ? (self::$photoFileMap[$this->nisn] ?? null) : null;

        return $extension ? asset("student_photos/{$this->nisn}.{$extension}") : null;
    }

    /**
     * @return array<string, string>
     */
    private static function buildPhotoFileMap(): array
    {
        $priority = ['jpg' => 1, 'png' => 2, 'jpeg' => 3, 'webp' => 4];
        $map = [];
        $directory = public_path('student_photos');

        if (!is_dir($directory)) {
            return $map;
        }

        foreach (scandir($directory) ?: [] as $filename) {
            $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (!isset($priority[$extension])) {
                continue;
            }

            $nisn = pathinfo($filename, PATHINFO_FILENAME);
            if (!isset($map[$nisn]) || $priority[$extension] < $priority[$map[$nisn]]) {
                $map[$nisn] = $extension;
            }
        }

        return $map;
    }

    public function class()
    {
        return $this->belongsTo(SchoolClass::class, 'class_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function authUser()
    {
        return $this->belongsTo(User::class, 'auth_user_id');
    }

    public function grades()
    {
        return $this->hasMany(Grade::class);
    }

    public function attendances()
    {
        return $this->hasMany(Attendance::class);
    }

    public function libraryLoans()
    {
        return $this->hasMany(LibraryLoan::class);
    }

    public function infractions()
    {
        return $this->hasMany(Infraction::class);
    }

    public function studentNotes()
    {
        return $this->hasMany(StudentNote::class);
    }

    public function parentReports()
    {
        return $this->hasMany(ParentReport::class);
    }
}
