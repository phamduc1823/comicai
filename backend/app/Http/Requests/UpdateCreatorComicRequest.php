<?php

namespace App\Http\Requests;

use App\Models\Comic;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCreatorComicRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $comicId = $this->route('id') ?? $this->route('comic');
        $comic = $comicId instanceof Comic ? $comicId : Comic::find($comicId);

        if (! $comic) {
            return false;
        }

        return $this->user()?->can('update', $comic) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'required', 'string', 'min:2', 'max:200'],
            'author_name' => ['sometimes', 'required', 'string', 'min:2', 'max:150'],
            'cover' => [
                'nullable',
                'file',
                'image',
                'mimes:jpeg,png,webp',
                'mimetypes:image/jpeg,image/png,image/webp',
                'max:5120',
            ],
            'description' => ['nullable', 'string', 'max:5000'],
            'alternative_titles' => ['nullable', 'string', 'max:255'],
            'age_rating' => ['sometimes', 'nullable', 'string', 'in:all,13+,16+,18+'],
            'status' => ['sometimes', 'nullable', 'string', 'in:ongoing,completed'],
            'is_vip' => ['sometimes', 'nullable', 'boolean'],
            'price' => [
                'sometimes',
                'nullable',
                'integer',
                'min:0',
                'max:' . (int) config('vip.comic_pricing.max_price', 500),
                function ($attribute, $value, $fail) {
                    $comic = $this->route('id') ? \App\Models\Comic::find($this->route('id')) : null;
                    $isVip = $this->has('is_vip')
                        ? filter_var($this->input('is_vip'), FILTER_VALIDATE_BOOLEAN)
                        : (bool) ($comic?->is_vip ?? false);

                    $minPrice = (int) config('vip.comic_pricing.min_price', 10);
                    $maxPrice = (int) config('vip.comic_pricing.max_price', 500);

                    if ($isVip) {
                        if ($value === null || (int) $value < $minPrice || (int) $value > $maxPrice) {
                            $fail("Giá truyện VIP phải nằm trong khoảng từ {$minPrice} đến {$maxPrice} Coin.");
                        }
                    }
                },
            ],
            'genres' => ['sometimes', 'required', 'array', 'min:1'],
            'genres.*' => ['integer', 'exists:genres,id'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['integer', 'distinct', 'exists:tags,id'],
        ];
    }

    /**
     * Custom attribute names for validation error messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'title' => 'tiêu đề truyện',
            'author_name' => 'tên tác giả',
            'cover' => 'ảnh bìa',
            'description' => 'mô tả truyện',
            'genres' => 'thể loại',
            'tags' => 'nhãn đặc điểm',
        ];
    }
}
