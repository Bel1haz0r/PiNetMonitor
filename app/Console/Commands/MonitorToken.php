<?php

namespace App\Console\Commands;

use App\Models\ApiToken;
use Illuminate\Console\Command;

class MonitorToken extends Command
{
    protected $signature = 'monitor:token {action=list : list, create or revoke} {value? : name for create, id for revoke}';

    protected $description = 'Manage access tokens for the phone app and other remote clients';

    public function handle(): int
    {
        switch ($this->argument('action')) {
            case 'create':
                [$row, $plain] = ApiToken::issue((string) ($this->argument('value') ?: 'token'));
                $this->line("Token #{$row->id} \"{$row->name}\" — shown only now, store it in the app:");
                $this->line($plain);

                return self::SUCCESS;
            case 'revoke':
                $deleted = ApiToken::query()->whereKey((int) $this->argument('value'))->delete();
                $this->line($deleted ? 'Revoked.' : 'No token with that id.');

                return $deleted ? self::SUCCESS : self::FAILURE;
            case 'list':
                $this->table(['id', 'name', 'starts with', 'created', 'last used'], ApiToken::query()->orderBy('id')->get()->map(fn ($t) => [
                    $t->id, $t->name, $t->hint.'…', $t->created_at->toDateTimeString(), $t->last_used_at?->toDateTimeString() ?? 'never',
                ]));

                return self::SUCCESS;
        }
        $this->error('Unknown action. Use list, create or revoke.');

        return self::FAILURE;
    }
}
