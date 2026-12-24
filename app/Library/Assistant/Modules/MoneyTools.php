<?php

namespace App\Library\Assistant\Modules;

final class MoneyTools implements AssistantToolProvider
{
    public function module(): string
    {
        return 'money';
    }

    public function reads(): array
    {
        return [
            \App\Library\Assistant\Tools\Money\OverduePaymentsTool::class,
        ];
    }

    public function actions(): array
    {
        return [
            \App\Library\Assistant\Tools\Money\VoidDocumentTool::class,
            \App\Library\Assistant\Tools\Money\CreatePackageTool::class,
            \App\Library\Assistant\Tools\Money\DraftDocumentTool::class,
            \App\Library\Assistant\Tools\Money\SendDocumentTool::class,
        ];
    }

    public function keywords(): array
    {
        return ['invoice', 'quote', 'proposal', 'contract', 'package', 'product', 'price', 'payment', 'payments', 'overdue', 'owe', 'unpaid', 'deposit'];
    }
}
