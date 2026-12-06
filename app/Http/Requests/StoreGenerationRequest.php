<?php

namespace App\Http\Requests;

use App\Services\Pixelforge\Enums\GenerationQuality;
use App\Services\Pixelforge\Enums\GenerationSize;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreGenerationRequest extends FormRequest
{
    /**
     * The only fields a submission may carry. Pixelforge rejects unknown
     * parameters, so we reject them here before anything is queued.
     */
    public const array FIELDS = ['prompt', 'size', 'quality', 'reference_images'];

    public const int PROMPT_MAX_LENGTH = 4000;

    public const int REFERENCE_IMAGES_MAX = 4;

    public const int REFERENCE_IMAGE_MAX_LENGTH = 2048;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:'.self::PROMPT_MAX_LENGTH],
            'size' => ['sometimes', 'string', Rule::enum(GenerationSize::class)],
            'quality' => ['sometimes', 'string', Rule::enum(GenerationQuality::class)],
            'reference_images' => ['sometimes', 'array', 'list', 'max:'.self::REFERENCE_IMAGES_MAX],
            'reference_images.*' => ['required', 'string', 'max:'.self::REFERENCE_IMAGE_MAX_LENGTH, 'url:http,https'],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                // _token is sent by plain HTML forms and is checked by the CSRF middleware.
                $unknown = array_diff(array_keys($this->all()), [...self::FIELDS, '_token']);

                foreach ($unknown as $field) {
                    $validator->errors()->add((string) $field, __('The :field field is not allowed.', ['field' => $field]));
                }
            },
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reference_images.max' => __('At most 4 reference images are allowed.'),
            'reference_images.*.url' => __('Each reference image must be an http or https URL.'),
        ];
    }
}
