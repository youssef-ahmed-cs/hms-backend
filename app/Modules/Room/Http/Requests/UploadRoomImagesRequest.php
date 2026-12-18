<?php

namespace App\Modules\Room\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class UploadRoomImagesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'image' => ['required_without:images', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'],
            'is_primary' => ['nullable', 'boolean'],
        ];

        if (is_array($this->file('images'))) {
            $rules['images'] = ['required_without:image', 'array', 'min:1'];
            $rules['images.*'] = ['required', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'];
        } else {
            $rules['images'] = ['required_without:image', 'image', 'mimes:jpeg,png,jpg,webp', 'max:5120'];
        }

        return $rules;
    }

    /**
     * Collect all uploaded image files whether sent via `images[]`, `images`, or `image`.
     *
     * @return array<int, UploadedFile>
     */
    public function uploadedImages(): array
    {
        $images = $this->file('images');

        if ($images instanceof UploadedFile) {
            return [$images];
        }

        if (is_array($images)) {
            return array_values(array_filter($images, fn ($file) => $file instanceof UploadedFile));
        }

        $single = $this->file('image');

        return $single instanceof UploadedFile ? [$single] : [];
    }
}
