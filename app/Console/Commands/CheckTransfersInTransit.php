<?php

namespace App\Console\Commands;

use App\Models\Inventory\StockTransfer;
use App\Models\SystemNotification;
use Illuminate\Console\Command;

class CheckTransfersInTransit extends Command
{
    protected $signature = 'app:check-transfers-in-transit';

    protected $description = 'Avisa das transferências que seguem em trânsito há mais dias do que o limite (config inventory.transit_alert_days)';

    public function handle(): int
    {
        $days = max(1, (int) config('inventory.transit_alert_days'));
        $limit = now()->subDays($days);
        $notified = 0;

        // Sem sessão não há filtro por empresa: percorre as de todas
        $late = StockTransfer::withoutGlobalScopes()
            ->with(['fromWarehouse', 'toWarehouse'])
            ->where('status', 'in_transit')
            ->where('shipped_at', '<=', $limit)
            ->get();

        foreach ($late as $transfer) {
            $link = "/inventory/transfers/{$transfer->id}";

            // Um aviso por transferência de cada vez: só se repete passados outros `$days` dias, lido ou não
            $recent = SystemNotification::where('company_id', $transfer->company_id)
                ->where('type', 'transfer_overdue')
                ->where('link', $link)
                ->where('created_at', '>', $limit)
                ->exists();

            if ($recent) {
                continue;
            }

            $inTransit = $transfer->days_in_transit;

            SystemNotification::create([
                'company_id' => $transfer->company_id,
                'type' => 'transfer_overdue',
                'title' => 'Transferência em trânsito há muito tempo',
                'message' => "A transferência #{$transfer->id} de {$transfer->fromWarehouse?->name} para {$transfer->toWarehouse?->name} segue em trânsito há {$inTransit} dias (enviada em {$transfer->shipped_at->format('d/m/Y')}).",
                'link' => $link,
                'is_read' => false,
            ]);

            $notified++;
        }

        $this->info("Transferências em trânsito há mais de {$days} dias: {$late->count()}; avisos novos: {$notified}.");

        return self::SUCCESS;
    }
}
