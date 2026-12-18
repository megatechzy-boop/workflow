<?php

namespace App\Models;

use App\Enums\Role;
use App\Support\FileStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Asset extends Model
{
    protected $fillable = ['client_id', 'calendar_item_id', 'uploaded_by', 'path', 'original_name', 'mime', 'size'];

    /** A Customer's upload that is not pinned is deleted this many days after upload (its people are told 15 days before).
     *  Team uploads (logo, brand kit, library) and pinned files go to Backblaze B2 and are never deleted. */
    public const KEEP_DAYS = 60;

    public const NOTICE_DAYS = 15;

    /** Several files in one ZIP: at most this much together */
    public const ZIP_MB = 300;

    protected $attributes = ['disk' => 'local', 'pinned' => false];

    protected function casts(): array
    {
        return ['pinned' => 'boolean', 'delete_after' => 'datetime', 'delete_notice_at' => 'datetime'];
    }

    /** Uploaded by a Customer: goes to R2 and is deleted after 60 days unless pinned (StorageRules) */
    public function fromCustomer(): bool
    {
        return $this->uploader?->role === Role::Client;
    }

    /** Pin a Customer's upload: Admin or a team member of the brand, not the Customer */
    /** "Post" picker on a file: the team that plans posts (not Designers / Editors, not the Customer) */
    public function canLink(User $user): bool
    {
        return $user->role !== Role::Client && ! $user->role->isCreator() && self::canAccessBrand($user, $this->client_id);
    }

    public function canPin(User $user): bool
    {
        return $this->fromCustomer() && $user->role !== Role::Client && self::canAccessBrand($user, $this->client_id);
    }

    /** Customers: own brand only; team: all brands */
    public static function canAccessBrand(User $user, int $clientId): bool
    {
        return $user->role === Role::Client ? $user->client_id === $clientId : $user->canSeeBrand($clientId);
    }

    /** See / download one file: anyone of the brand, or the Designer / Editor whose task is this file's calendar row */
    public function canOpen(User $user): bool
    {
        return self::canAccessBrand($user, $this->client_id)
            || ($this->calendar_item_id && Task::where('calendar_item_id', $this->calendar_item_id)->where('assigned_to', $user->id)->exists());
    }

    /** Rename: the uploader, Admin, or any team member of the brand (a Customer only their own files) */
    public function canRename(User $user): bool
    {
        return self::canAccessBrand($user, $this->client_id)
            && ($this->uploaded_by === $user->id || ($user->role !== Role::Client));
    }

    /** The uploader or an Admin */
    public function canDelete(User $user): bool
    {
        return $this->uploaded_by === $user->id || $user->isAdmin();
    }

    /** "Diwali poster" + ".jpg" of the stored name: the extension never changes */
    public function extension(): string
    {
        $ext = pathinfo($this->original_name, PATHINFO_EXTENSION);

        return $ext !== '' ? '.'.$ext : '';
    }

    public function baseName(): string
    {
        return pathinfo($this->original_name, PATHINFO_FILENAME);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    public function isVideo(): bool
    {
        return str_starts_with($this->mime, 'video/');
    }

    public function sizeLabel(): string
    {
        return $this->size >= 1048576 ? round($this->size / 1048576, 1).' MB' : max(1, round($this->size / 1024)).' KB';
    }

    protected static function booted(): void
    {
        static::creating(function (Asset $a) {
            if (! $a->pinned && ! $a->delete_after && $a->fromCustomer()) {
                $a->delete_after = now()->addDays(self::KEEP_DAYS);
            }
        });
        // Delete the file together with the record (the picture of a video is always on this server)
        static::deleted(function (Asset $a) {
            FileStore::delete([[$a->disk, $a->path]]);
            Storage::disk('local')->delete(array_filter([$a->thumb_path]));
        });
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(CalendarItem::class, 'calendar_item_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
