<?php

namespace App\Http\Requests\Messages;

use App\Models\User;
use App\Services\MessageFolderService;
use App\Support\Permission;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Making, renaming or deleting a folder for message groups (13-19). Only a holder of
 * `messages.manage` may (403), the same people who make the groups. Where a folder sits is chosen
 * once, when it is made.
 */
class MessageFolderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->hasPermission(Permission::MessagesManage);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->isMethod('DELETE')) {
            return [];
        }

        return [
            'name' => ['required', 'string', 'max:80'],
            'icon' => ['nullable', 'string', Rule::in(MessageFolderService::ICONS)],
            'parent_id' => $this->isMethod('POST') ? ['nullable', 'integer'] : ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['name.required' => 'Give the folder a name.'];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }
    }

    public function name(): string
    {
        return trim((string) $this->validated('name'));
    }

    public function icon(): ?string
    {
        $icon = $this->validated('icon');

        return is_string($icon) ? $icon : null;
    }

    public function parentId(): ?int
    {
        $id = $this->validated('parent_id');

        return $id === null ? null : (int) $id;
    }
}
