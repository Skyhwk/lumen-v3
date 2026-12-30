<?php
namespace App\Observers;

use Illuminate\Support\Facades\Log;

class ModelObserver
{

    public function updating($model)
    {
        $original = $model->getOriginal();
        $changes = $model->getDirty();
        $this->write('transaction', 'Before Update Model '.get_class($model).':', ['original' => $original]);
        $this->write('transaction', 'Changes:', ['changes' => $changes]);
    }

    public function updated($model)
    {
        $this->write('transaction', 'After Update Model '.get_class($model).':', ['commit' => $model->toArray()]);
    }


    public function deleted($model)
    {
        $this->write('delete', 'Delete from Model '.get_class($model).':', ['data' => $model->toArray()]);
    }

    private function write(string $channel, string $message, array $context): void
    {
        try {
            Log::channel($channel)->info($message, $context);
        } catch (\Throwable $e) {
            // Logging must not abort the model update.
        }
    }
}
