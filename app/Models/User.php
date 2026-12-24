<?php

namespace App\Models;

use App\Services\SecurityLog;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'username',
        'birthday',
        'profile_photo_path',
        'about_me',
        'is_admin',
        'profile_views',
        'preferences',
        'notifications',
        'language',
        'timezone',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'birthday' => 'date',
            'is_admin' => 'boolean',
            'preferences' => 'array',
            'notifications' => 'array',
        ];
    }

    /**
     * Every way of changing a user passes here: website, API and admin panel.
     */
    protected static function booted(): void
    {
        static::created(function (User $user) {
            if ($user->is_admin) {
                SecurityLog::write('user.admin_created', ['user_id' => $user->id]);
            }
        });

        static::updated(function (User $user) {
            if ($user->wasChanged('password')) {
                $user->tokens()->delete(); // a stolen API token must not survive a password change
                SecurityLog::write('user.password_changed', ['user_id' => $user->id]);
            }

            if ($user->wasChanged('is_admin')) {
                SecurityLog::write('user.role_changed', ['user_id' => $user->id, 'is_admin' => $user->is_admin]);
            }
        });

        static::deleted(fn (User $user) => SecurityLog::write('user.deleted', ['user_id' => $user->id]));
    }

    /**
     * Email and birthday are only for the user and for admins.
     */
    public function showsPrivateDataTo(?User $viewer): bool
    {
        return $viewer !== null && ($viewer->is($this) || $viewer->isAdmin());
    }

    /**
     * Check if the user is an admin.
     */
    public function isAdmin(): bool
    {
        return $this->is_admin === true;
    }

    /**
     * Get the manga favorites for the user.
     */
    public function favorites()
    {
        return $this->belongsToMany(Manga::class, 'favorites')
                    ->withTimestamps();
    }

    /**
     * Get the comments for the user.
     */
    public function comments()
    {
        return $this->hasMany(NewsComment::class);
    }

    /**
     * Get the news articles created by the user (if user_id exists in news table).
     */
    public function news()
    {
        return $this->hasMany(News::class);
    }

    /**
     * Get the contacts submitted by the user (if user_id exists in contacts table).
     */
    public function contacts()
    {
        return $this->hasMany(Contact::class);
    }

    /**
     * Get the user's full profile photo URL.
     */
    public function getProfilePhotoUrlAttribute()
    {
        if ($this->profile_photo_path) {
            return asset('storage/' . $this->profile_photo_path);
        }
        
        return null;
    }
}
