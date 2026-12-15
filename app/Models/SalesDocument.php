<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/** Sales > Documents: one common set of files for the sales team (Admin uploads, everyone with the CRM opens and shares) */
class SalesDocument extends Model
{
    /** Folder names offered when uploading (any other name can be typed) */
    public const FOLDERS = ['Rate card', 'Brochure', 'Company profile', 'Proposal', 'Case studies', 'Portfolio'];

    /** A client's link (WhatsApp) opens without login this many days */
    public const LINK_DAYS = 7;

    protected $fillable = ['folder', 'title', 'disk', 'path', 'original_name', 'mime', 'size', 'uploaded_by'];

    protected $attributes = ['disk' => 'local'];

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** pdf, image, video or file (Word, Excel, PPT: no preview in the browser) */
    public function kind(): string
    {
        return match (true) {
            $this->mime === 'application/pdf' => 'pdf',
            str_starts_with($this->mime, 'image/') => 'image',
            str_starts_with($this->mime, 'video/') => 'video',
            default => 'file',
        };
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->original_name, PATHINFO_EXTENSION));
    }

    /** "Rate card 2027.pdf": the title with the file's own extension */
    public function fileName(): string
    {
        $ext = $this->extension();
        $name = trim(preg_replace('/[\\\\\/:*?"<>|]+/', ' ', $this->title)) ?: 'document';

        return $ext ? "$name.$ext" : $name;
    }

    public function sizeLabel(): string
    {
        return $this->size >= 1048576 ? round($this->size / 1048576, 1).' MB' : max(1, round($this->size / 1024)).' KB';
    }

    /** Link for the client (no login), valid LINK_DAYS days */
    public function shareUrl(): string
    {
        return URL::temporarySignedRoute('sales-documents.public', now()->addDays(self::LINK_DAYS), $this);
    }

    /** WhatsApp message: title + link */
    public function shareText(): string
    {
        return $this->title."\n".$this->shareUrl();
    }
}
