<?php

namespace App\Services\Support;

use Illuminate\Http\UploadedFile;

/** Same pattern as the reward_logo upload: move() into public/, store full URL in ONE column. Max 3MB, image / pdf. */
class SupportUploader
{
    public static function rules(): array
    {
        return ['nullable', 'file', 'max:' . config('support.attachment.max_kb', 3072),
            'mimes:' . implode(',', config('support.attachment.mimes', ['jpg', 'jpeg', 'png', 'pdf']))];
    }

    public static function store(?UploadedFile $file): ?string
    {
        if (!$file) return null;

        $originalName = cleanImageName($file->getClientOriginalName());
        $imageName = $originalName . '_' . time() . '_' . uniqid() . '.' . strtolower($file->getClientOriginalExtension());
        $dir = config('support.attachment.dir', 'uploads/support');
        $file->move(public_path($dir), $imageName);

        return rtrim(config('app.url'), '/') . '/' . $dir . '/' . $imageName;   // swap for $this->APP_URL if you prefer
    }
}