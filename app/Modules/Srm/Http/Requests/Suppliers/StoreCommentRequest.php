<?php

namespace App\Modules\Srm\Http\Requests\Suppliers;

use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * A new comment is about the supplier itself, or about one of its own contracts.
 */
class StoreCommentRequest extends CommentRequest
{
    public function authorize(): bool
    {
        return ! $this->filled('contract_id') || $this->user()->can('viewDetails', Contract::class);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $supplier = $this->route('supplier');
        assert($supplier instanceof Supplier);

        return [
            ...parent::rules(),
            'contract_id' => [
                'nullable', 'integer',
                Rule::exists('contracts', 'id')->where('supplier_id', $supplier->id),
            ],
        ];
    }

    /**
     * The form sends the contract it is on, so a refused one was deleted after the page was opened.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'contract_id' => __('This contract is no longer there. Reload the page.'),
        ];
    }
}
