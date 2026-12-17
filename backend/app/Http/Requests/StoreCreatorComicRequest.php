<?php

namespace App\Http\Requests;

use App\Models\Comic;
use Illuminate\Foundation\Http\FormRequest;

class StoreCreatorComicRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', Comic::class) ?? false;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:2', 'max:200'],
            'author_name' => ['required', 'string', 'min:2', 'max:150'],
            'cover' => [
                'required',
                'file',
                'image',
                'mimes:jpeg,png,webp',
                'mimetypes:image/jpeg,image/png,image/webp',
                'max:5120',
            ],
            'description' => ['nullable', 'string', 'max:5000'],
            'alternative_titles' => ['nullable', 'string', 'max:255'],
            'age_rating' => ['nullable', 'string', 'in:all,13+,16+,18+'],
            'status' => ['nullable', 'string', 'in:ongoing,completed'],
            'is_vip' => ['nullable', 'boolean'],
            'price' => [
                'nullable',
                'integer',
                'min:0',
                'max:' . (int) config('vip.comic_pricing.max_price', 500),
                function ($attribute, $value, $fail) {
                    $isVip = filter_var($this->input('is_vip', false), FILTER_VALIDATE_BOOLEAN);
                    $minPrice = (int) config('vip.comic_pricing.min_price', 10);
                    $maxPrice = (int) config('vip.comic_pricing.max_price', 500);
                    if ($isVip) {
                        if ($value === null || (int) $value < $minPrice || (int) $value > $maxPrice) {
                            $fail("Giá truyện VIP phải nằm trong khoảng từ {$minPrice} đến {$maxPrice} Coin.");
                        }
                    }
                },
            ],
            'genres' => ['required', 'array', 'min:1'],
            'genres.*' => ['integer', 'exists:genres,id'],
            'tags' => ['nullable', 'array', 'max:10'],
            'tags.*' => ['integer', 'distinct', 'exists:tags,id'],
            'copyright_confirmed' => ['required', 'accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = 'Bạn phải xác nhận quyền sử dụng nội dung và đồng ý với chính sách bản quyền trước khi đăng truyện.';

        return [
            'copyright_confirmed.required' => $message,
            'copyright_confirmed.accepted' => $message,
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
