<?php
// LOCATION: app/Models/Applicant/AppendOnlyBuilder.php — query builder for append-only tables: bulk update/delete through Eloquent is refused (model events alone do not cover it).

namespace App\Models\Applicant;

use Illuminate\Database\Eloquent\Builder;

class AppendOnlyBuilder extends Builder
{
    public function update(array $values) { throw new \LogicException('Audit records are append-only.'); }
    public function delete() { throw new \LogicException('Audit records are append-only.'); }
    public function forceDelete() { throw new \LogicException('Audit records are append-only.'); }
    public function increment($column, $amount = 1, array $extra = []) { throw new \LogicException('Audit records are append-only.'); }
    public function decrement($column, $amount = 1, array $extra = []) { throw new \LogicException('Audit records are append-only.'); }
    public function truncate() { throw new \LogicException('Audit records are append-only.'); }
}
