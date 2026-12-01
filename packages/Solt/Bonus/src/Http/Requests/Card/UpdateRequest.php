<?php

namespace Solt\Bonus\Http\Requests\Card;

use Carbon\Carbon;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRequest extends FormRequest{

     /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'short_code' => ['required', 'string', 'unique:cards,short_code,'.$this->short_code.',short_code,deleted_at,NULL', 'min:9', 'max:13'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],      // фамилия
            'firstname' => ['sometimes', 'required', 'string', 'max:255'], // имя
            'lastname' => ['sometimes', 'nullable', 'string', 'max:255'],  // отчество
            'birthdate' => ['sometimes', 'nullable', 'date'],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'unique:cards,phone,'.$this->short_code.',short_code,deleted_at,NULL', 'max:12', 'regex:/(\\+7)[0-9]{10}/'],
            'city'  => ['sometimes', 'nullable', 'string', 'max:255'],
            'gender'  => ['sometimes', 'nullable', 'integer', 'between:0,1'],
            'newsletter_agree' => ['sometimes', 'nullable', 'integer', 'between:0,1'],
            'guid'  => ['sometimes', 'required', 'string', 'max:255'],
            'status'  => ['sometimes', 'required', 'integer', 'between:0,2']
        ];
    }

    /** Пустые строки из 1С считаем отсутствующими значениями. */
    protected function prepareForValidation()
    {
        $this->merge(array_map(fn ($v) => $v === '' ? null : $v, $this->only(['lastname', 'birthdate', 'email', 'phone', 'city', 'gender', 'newsletter_agree'])));
    }

    protected function passedValidation()
    {
        $merge = [];
        if ($this->has('gender'))           $merge['gender'] = $this->input('gender') ?? 0;
        if ($this->has('newsletter_agree')) $merge['newsletter_agree'] = $this->input('newsletter_agree') ?? 0;
        if ($this->has('birthdate'))        $merge['birthdate'] = !empty($this->birthdate) ? Carbon::parse($this->birthdate)->format('Y-m-d') : null;
        $this->merge($merge);
    }
}
