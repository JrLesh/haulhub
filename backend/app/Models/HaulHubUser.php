<?php
namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;

final class HaulHubUser extends Authenticatable
{
    use HasUuids;
    protected $table = 'haulhub.users';
    public $timestamps = false;
    public $incrementing = false;
    protected $keyType = 'string';
    protected $fillable = ['email', 'full_name', 'password_hash'];
    protected $hidden = ['password_hash'];
    protected function casts(): array { return ['email_verified_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime']; }
    public function getAuthPasswordName(): string { return 'password_hash'; }
    // Persistent remember-me cookies are deliberately disabled for this release.
    public function getRememberTokenName(): string { return ''; }
}
