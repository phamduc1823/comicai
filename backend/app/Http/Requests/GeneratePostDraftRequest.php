<?php

namespace App\Http\Requests;

use App\Models\Post;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GeneratePostDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Whoever may create a post may draft one.
        return $this->user()?->can('create', Post::class) ?? false;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'mode' => ['required', 'string', Rule::in(['write', 'ideas'])],
            'topic' => ['required', 'string', 'max:'.(int) config('ai.post_generator.max_topic_length', 500)],
            'style' => ['required', 'string', Rule::in(array_keys((array) config('ai.post_generator.styles')))],
            'length' => ['nullable', 'required_if:mode,write', 'string', Rule::in(array_keys((array) config('ai.post_generator.lengths')))],
            // Existence and approval are checked by the service, with its own error code.
            'comic_id' => ['nullable', 'integer'],
            'client_request_id' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['topic' => 'chủ đề', 'style' => 'phong cách', 'length' => 'độ dài', 'client_request_id' => 'mã yêu cầu'];
    }
}
