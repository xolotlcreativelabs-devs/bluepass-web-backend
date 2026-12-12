<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class RegisterSellerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $name = $this->input('name');

        if (is_string($name)) {
            $this->merge([
                'name' => trim($name),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'idToken' => [
                'required',
                'string',
                'max:16384',
            ],

            'name' => [
                'required',
                'string',
                'min:2',
                'max:100',
                'not_regex:/[\x00-\x1F\x7F]/',
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $allowedFields = [
                'idToken',
                'name',
            ];

            $unauthorizedFields = array_diff(
                array_keys($this->all()),
                $allowedFields
            );

            if (
                $unauthorizedFields !== [] ||
                $this->query() !== []
            ) {
                $validator->errors()->add(
                    'fields',
                    'Se enviaron campos no autorizados.'
                );
            }
        });
    }

    protected function failedValidation(
        Validator $validator
    ): void {
        throw new HttpResponseException(
            response()->json([
                'message' => 'Los datos proporcionados no son válidos.',
                'errors' => $validator->errors(),
            ], 422)->header(
                'Cache-Control',
                'private, no-store'
            )
        );
    }

    public function messages(): array
    {
        return [
            'idToken.required' =>
                'El token de Firebase es obligatorio.',

            'idToken.string' =>
                'El token de Firebase debe ser válido.',

            'idToken.max' =>
                'El token de Firebase no es válido.',

            'name.required' =>
                'El nombre es obligatorio.',

            'name.string' =>
                'El nombre debe ser texto.',

            'name.min' =>
                'El nombre debe tener al menos 2 caracteres.',

            'name.max' =>
                'El nombre no puede superar 100 caracteres.',

            'name.not_regex' =>
                'El nombre contiene caracteres no permitidos.',
        ];
    }
}