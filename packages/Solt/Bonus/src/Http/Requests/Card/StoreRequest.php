<?php

namespace Solt\Bonus\Http\Requests\Card;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class StoreRequest extends FormRequest{

     /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'short_code' => ['required', 'string', 'unique:cards,short_code,NULL,id,deleted_at,NULL', 'min:9', 'max:13'],
            'name' => ['required', 'string', 'max:255'],      // фамилия
            'firstname' => ['required', 'string', 'max:255'], // имя
            'lastname' => ['nullable', 'string', 'max:255'],  // отчество
            'birthdate' => ['nullable', 'date'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'unique:cards,phone,NULL,id,deleted_at,NULL', 'max:12', 'regex:/(\\+7)[0-9]{10}/'],
            'city'  => ['nullable', 'string', 'max:255'],
            'gender'  => ['nullable', 'integer', 'between:0,1'],
            'newsletter_agree' => ['nullable', 'integer', 'between:0,1'],
            'guid'  => ['required', 'string', 'max:255'],
            'status'  => ['required', 'integer', 'between:0,2']
        ];
    }

    /** Пустые строки из 1С считаем отсутствующими значениями. */
    protected function prepareForValidation()
    {
        $this->merge(array_map(fn ($v) => $v === '' ? null : $v, $this->only(['lastname', 'birthdate', 'email', 'phone', 'city', 'gender', 'newsletter_agree', 'guid'])));
    }

    protected function passedValidation()
    {
        $this->merge([
            'lastname'         => $this->input('lastname'),
            'gender'           => $this->input('gender') ?? 0,
            'newsletter_agree' => $this->input('newsletter_agree') ?? 0,
            'birthdate'        => !empty($this->birthdate) ? Carbon::parse($this->birthdate)->format('Y-m-d') : null,
        ]);
    }
}
