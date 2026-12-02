<?php

namespace Laracord\Bot\Concerns;

use Discord\Parts\Interactions\Command\Option;
use Illuminate\Support\Collection;
use Laracord\Bot\Hook;
use Laracord\Commands\ContextMenu;
use RuntimeException;
use Throwable;

use function React\Async\await;
use function React\Promise\all;

trait HasApplicationCommands
{
    /**
     * The registered slash commands.
     */
    protected array $slashCommands = [];

    /**
     * The registered context menus.
     */
    protected array $contextMenus = [];

    /**
     * Application command synchronization failures from the current boot.
     *
     * @var array<int, array{scope: string, commands: array<int, string>, exception: Throwable}>
     */
    protected array $applicationCommandSyncFailures = [];

    /**
     * Register the bot application commands.
     */
    protected function bootApplicationCommands(): self
    {
        $registered = collect($this->slashCommands)
            ->merge($this->contextMenus)
            ->filter(fn ($command) => $command->isEnabled())
            ->values();

        $this->synchronizeApplicationCommands($registered);

        if ($registered->isEmpty()) {
            return $this;
        }

        $registered->each(function ($command) {
            $name = $command->getName();

            $this->registerInteractions($name, $command->interactions());

            if ($command instanceof ContextMenu) {
                $menu = $command;

                $this->discord->listenCommand(
                    $name,
                    fn ($interaction) => rescue(fn () => $menu->maybeHandle($interaction))
                );

                $this->contextMenus[$menu::class] = $menu;

                return;
            }

            $subcommands = collect($command->getRegisteredOptions())
                ->filter(fn (Option $option) => $option->type === Option::SUB_COMMAND)
                ->map(fn (Option $subcommand) => [$name, $subcommand->name]);

            $subcommandGroups = collect($command->getRegisteredOptions())
                ->filter(fn (Option $option) => $option->type === Option::SUB_COMMAND_GROUP)
                ->flatMap(fn (Option $group) => collect($group->options)
                    ->filter(fn (Option $subcommand) => $subcommand->type === Option::SUB_COMMAND)
                    ->map(fn (Option $subcommand) => [$name, $group->name, $subcommand->name])
                );

            $subcommands = $subcommands->merge($subcommandGroups);

            if ($subcommands->isNotEmpty()) {
                $subcommands->each(fn ($names) => $this->discord->listenCommand(
                    $names,
                    fn ($interaction) => rescue(fn () => $command->maybeHandle($interaction)),
                    fn ($interaction) => rescue(fn () => $command->maybeHandleAutocomplete($interaction))
                ));

                return;
            }

            $this->discord->listenCommand(
                $name,
                fn ($interaction) => rescue(fn () => $command->maybeHandle($interaction)),
                fn ($interaction) => rescue(fn () => $command->maybeHandleAutocomplete($interaction))
            );

            $this->slashCommands[$command::class] = $command;
        });

        $this->callHook(Hook::AFTER_APPLICATION_COMMANDS_REGISTERED);

        return $this;
    }

    /**
     * Synchronize all application command scopes with Discord.
     */
    protected function synchronizeApplicationCommands(Collection $commands): void
    {
        $this->applicationCommandSyncFailures = [];

        $desired = $commands->groupBy(fn ($command) => $this->applicationCommandScope($command->getGuild()));
        $scopes = collect([
            'global' => [
                'label' => 'global',
                'repository' => $this->discord->application->commands,
            ],
        ]);

        foreach ($this->discord->guilds as $guild) {
            $scopes->put($this->applicationCommandScope($guild->id), [
                'label' => "guild {$guild->id}",
                'repository' => $guild->commands,
            ]);
        }

        $desired->keys()
            ->reject(fn (string $scope) => $scopes->has($scope))
            ->each(function (string $scope) use ($desired) {
                $guildId = str($scope)->after('guild:')->toString();
                $exception = new RuntimeException("Guild {$guildId} is not available to the Discord client.");

                $this->recordApplicationCommandSyncFailure(
                    "guild {$guildId}",
                    $this->applicationCommandIdentities($desired->get($scope)),
                    $exception,
                );
            });

        $reads = $scopes->map(fn (array $scope) => $scope['repository']->freshen()->then(
            fn ($repository) => ['repository' => $repository],
            fn (Throwable $exception) => ['exception' => $exception],
        ));

        $reads = collect(await(all($reads->all())));
        $writes = [];

        foreach ($scopes as $scopeKey => $scope) {
            $scopeCommands = collect($desired->get($scopeKey, []));
            $identities = $this->applicationCommandIdentities($scopeCommands);
            $read = $reads->get($scopeKey);

            if (isset($read['exception'])) {
                $this->recordApplicationCommandSyncFailure(
                    $scope['label'],
                    $identities,
                    $read['exception'],
                );

                continue;
            }

            try {
                $payload = $this->applicationCommandPayloads($scopeCommands, $scopeKey === 'global');
            } catch (Throwable $exception) {
                $this->recordApplicationCommandSyncFailure($scope['label'], $identities, $exception);

                continue;
            }

            $current = collect($read['repository']->toArray())
                ->map(fn ($command) => $command->getCreatableAttributes())
                ->all();

            if ($this->normalizeApplicationCommandSet($current) === $this->normalizeApplicationCommandSet($payload)) {
                $this->logger->debug("Application commands for {$scope['label']} are already synchronized.");

                continue;
            }

            $this->logger->info('Synchronizing <fg=blue>'.count($payload)."</> application command(s) for {$scope['label']}.");

            $writes[$scopeKey] = $scope['repository']->bulkOverwrite($payload)->then(
                fn () => ['synchronized' => true],
                fn (Throwable $exception) => ['exception' => $exception],
            );
        }

        if ($writes) {
            $results = collect(await(all($writes)));

            foreach ($results as $scopeKey => $result) {
                if (! isset($result['exception'])) {
                    continue;
                }

                $scope = $scopes->get($scopeKey);
                $this->recordApplicationCommandSyncFailure(
                    $scope['label'],
                    $this->applicationCommandIdentities(collect($desired->get($scopeKey, []))),
                    $result['exception'],
                );
            }
        }

        if ($this->hasApplicationCommandSyncFailures()) {
            $count = count($this->applicationCommandSyncFailures);
            $this->logger->error("Application command synchronization completed with {$count} failed scope(s). The bot will continue in a degraded state.");
        }
    }

    /**
     * Build the canonical command payload for a Discord scope.
     */
    protected function applicationCommandPayloads(Collection $commands, bool $global): array
    {
        $payloads = [];

        foreach ($commands as $command) {
            $identity = $this->applicationCommandIdentity($command);

            if (isset($payloads[$identity])) {
                throw new RuntimeException("Duplicate application command [{$identity}] in the same Discord scope.");
            }

            $payload = $command->create()->getCreatableAttributes();
            $payload['type'] = $command->getType();
            $payload['nsfw'] = $command->isNsfw();

            if ($global) {
                $payload['dm_permission'] = $command->canDirectMessage();
            } else {
                unset($payload['dm_permission'], $payload['contexts'], $payload['integration_types']);
            }

            $payloads[$identity] = $payload;
        }

        ksort($payloads);

        return array_values($payloads);
    }

    /**
     * Normalize a Discord command set for stable comparisons.
     */
    protected function normalizeApplicationCommandSet(array $commands): array
    {
        $normalized = [];

        foreach ($commands as $command) {
            $command = $this->normalizeApplicationCommandValue($command);
            unset($command['id'], $command['application_id'], $command['guild_id'], $command['version'], $command['default_permission']);

            $command['type'] ??= 1;
            $command['nsfw'] ??= false;

            if ($command['type'] === 1) {
                $command['options'] ??= [];
            }

            $identity = $command['type'].':'.$command['name'];
            $normalized[$identity] = $this->normalizeApplicationCommandValue($command);
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * Recursively normalize Discord values without reordering list values.
     */
    protected function normalizeApplicationCommandValue(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = json_decode(json_encode($value), true);
        }

        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => $this->normalizeApplicationCommandValue($item), $value);
    }

    /**
     * Get a command's identity within a Discord scope.
     */
    protected function applicationCommandIdentity($command): string
    {
        return $command->getType().':'.$command->getName();
    }

    /**
     * Get the command identities for a Discord scope.
     */
    protected function applicationCommandIdentities(Collection $commands): array
    {
        return $commands
            ->map(fn ($command) => $this->applicationCommandIdentity($command))
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Get the internal key for a Discord command scope.
     */
    protected function applicationCommandScope(?string $guildId): string
    {
        return $guildId ? "guild:{$guildId}" : 'global';
    }

    /**
     * Record and report a command synchronization failure.
     */
    protected function recordApplicationCommandSyncFailure(string $scope, array $commands, Throwable $exception): void
    {
        $this->applicationCommandSyncFailures[] = compact('scope', 'commands', 'exception');

        $identities = $commands ? implode(', ', $commands) : 'none';
        $class = $exception::class;

        $this->logger->error("Application command synchronization failed for {$scope} ({$identities}): [{$class}] {$exception->getMessage()}.");
    }

    /**
     * Determine whether the current boot has command synchronization failures.
     */
    protected function hasApplicationCommandSyncFailures(): bool
    {
        return $this->applicationCommandSyncFailures !== [];
    }
}
