<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class SeatMapDraftValidator
{
    public function validate(array $input): array
    {
        $validator = Validator::make($input, [
            'revision' => [
                'required',
                'integer',
                'min:0',
                'max:2147483646',
            ],

            'document' => [
                'required',
                'array:width,height,elements',
            ],

            'document.width' => [
                'required',
                'integer',
                'min:300',
                'max:4000',
            ],

            'document.height' => [
                'required',
                'integer',
                'min:300',
                'max:4000',
            ],

            'document.elements' => [
                'present',
                'array',
                'max:100',
            ],

            'document.elements.*' => [
                'required',
                'array',
            ],

            'document.elements.*.id' => [
                'required',
                'string',
                'distinct:strict',
                'regex:/\A[A-Za-z0-9_-]{1,128}\z/',
            ],

            'document.elements.*.name' => [
                'required',
                'string',
                'max:150',
            ],

            'document.elements.*.kind' => [
                'required',
                'string',
                'max:40',
            ],

            'document.elements.*.x' => [
                'required',
                'numeric',
                'between:-6000,6000',
            ],

            'document.elements.*.y' => [
                'required',
                'numeric',
                'between:-6000,6000',
            ],

            'document.elements.*.rotation' => [
                'required',
                'numeric',
                'between:-3600,3600',
            ],

            'document.elements.*.color' => [
                'required',
                'string',
                'regex:/\A#[A-Fa-f0-9]{6}\z/',
            ],

            'document.elements.*.width' => [
                'sometimes',
                'numeric',
                'between:1,6000',
            ],

            'document.elements.*.height' => [
                'sometimes',
                'numeric',
                'between:1,6000',
            ],

            'document.elements.*.rows' => [
                'sometimes',
                'integer',
                'between:1,30',
            ],

            'document.elements.*.columns' => [
                'sometimes',
                'integer',
                'between:1,40',
            ],

            'document.elements.*.capacity' => [
                'sometimes',
                'integer',
                'between:0,100000',
            ],

            'document.elements.*.accessCategory' => [
                'sometimes',
                'string',
                'in:general,vip,preferente,custom',
            ],

            'document.elements.*.accessName' => [
                'sometimes',
                'nullable',
                'string',
                'max:80',
            ],

            'document.elements.*.ticketTypeId' => [
                'sometimes',
                'nullable',
                'string',
                'regex:/\A[A-Za-z0-9_-]{1,128}\z/',
            ],
        ]);

        $validator->after(function ($validator) use ($input) {
            if (array_diff(
                array_keys($input),
                ['revision', 'document']
            )) {
                $validator->errors()->add(
                    'document',
                    'Se enviaron campos no permitidos.'
                );
            }

            $document = $input['document'] ?? null;

            if (!is_array($document)) {
                return;
            }

            $elements = $document['elements'] ?? null;

            if (!is_array($elements)) {
                return;
            }

            if (!array_is_list($elements)) {
                $validator->errors()->add(
                    'document.elements',
                    'Los elementos deben ser una lista.'
                );

                return;
            }

            $seats = 0;

            foreach ($elements as $index => $element) {
                if (!is_array($element)) {
                    continue;
                }

                foreach ($element as $value) {
                    if (
                        is_array($value) ||
                        is_object($value) ||
                        (is_string($value) && strlen($value) > 1000) ||
                        (is_float($value) && !is_finite($value))
                    ) {
                        $validator->errors()->add(
                            "document.elements.$index",
                            'El elemento contiene datos invalidos.'
                        );
                    }
                }

                if (($element['kind'] ?? null) === 'numbered') {
                    $rows = $element['rows'] ?? null;
                    $columns = $element['columns'] ?? null;

                    if (
                        !is_int($rows) ||
                        !is_int($columns) ||
                        $rows < 1 ||
                        $rows > 30 ||
                        $columns < 1 ||
                        $columns > 40
                    ) {
                        $validator->errors()->add(
                            "document.elements.$index",
                            'La distribucion de asientos es invalida.'
                        );

                        continue;
                    }

                    $seats += $rows * $columns;
                }

                if (count($element) > 40) {
                    $validator->errors()->add(
                        "document.elements.$index",
                        'El elemento contiene demasiados atributos.'
                    );
                }
            }

            if ($seats > 10000) {
                $validator->errors()->add(
                    'document.elements',
                    'El croquis supera los 10000 asientos.'
                );
            }

            $json = json_encode($document);

            if ($json === false || strlen($json) > 200000) {
                $validator->errors()->add(
                    'document',
                    'El tamano del croquis supera el limite permitido.'
                );
            }
        });

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return [
            'revision' => (int) $input['revision'],
            'document' => $input['document'],
        ];
    }
}