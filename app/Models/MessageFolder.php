<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A folder in the Messages list (decision 13-19): a name and an icon that message groups sit in
 * (`conversations.folder_id`), or that holds other folders. It grants nothing to anybody.
 */
#[Fillable(['parent_id', 'name', 'icon', 'created_by'])]
class MessageFolder extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['parent_id' => 'integer', 'created_by' => 'integer'];
    }
}
