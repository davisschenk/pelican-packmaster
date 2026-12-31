@php
    use Cosmii02\ModpackManager\Models\PackUpdate;

    $policy = $this->policy();
    $installed = $this->installed();
    $pending = $this->pendingUpdate();
    $history = $this->history();
    $latest = $history->first();
    $labels = [
        PackUpdate::QUEUED => ['Queued', 'info'],
        PackUpdate::PREPARING => ['Backing up', 'info'],
        PackUpdate::INSTALLING => ['Installing', 'info'],
        PackUpdate::ROLLING_BACK => ['Rolling back', 'warning'],
        PackUpdate::SUCCEEDED => ['Updated', 'success'],
        PackUpdate::FAILED => ['Not started', 'gray'],
        PackUpdate::ROLLED_BACK => ['Rolled back', 'warning'],
        PackUpdate::ROLLBACK_FAILED => ['Needs attention', 'danger'],
    ];
@endphp

<x-filament-panels::page>
    <div class="flex flex-col gap-6" @if ($latest?->isActive()) wire:poll.5s @endif>
        <x-filament::section>
            <x-slot name="heading">{{ $installed ? "{$installed->modpack_name} {$installed->modpack_version}" : 'No pack linked' }}</x-slot>
            <x-slot name="description">
                @if (!$policy)
                    Automatic updates are off.
                @elseif ($policy->isPinned())
                    Pinned to version {{ $policy->version }}.
                @else
                    Follows the latest {{ $policy->channel }}, {{ $policy->minimumAgeDays }} days after it is published{{ $policy->window ? ", between {$policy->window} ({$policy->timezone})" : '' }}{{ $policy->onlyWhenEmpty ? ', when nobody is playing' : '' }}.
                @endif
                @if ($this->isDeclared())
                    These settings come from the server’s external configuration.
                @endif
            </x-slot>
            @if ($policy)
                {{ $this->lastResult() ?? 'Not checked yet.' }}
            @elseif (!$installed)
                Install a pack, or link the one you already have, on the Modpacks page.
            @endif
        </x-filament::section>

        @if ($pending)
            <x-filament::section>
                <x-slot name="heading">{{ $pending->to_label }} {{ $pending->approved ? 'is approved' : 'needs your approval' }}</x-slot>
                <x-slot name="description">{{ $pending->approval_reason }}</x-slot>
                {{ ($this->updateNowAction)(['update' => $pending->id]) }}
            </x-filament::section>
        @endif

        <x-filament::section>
            <x-slot name="heading">History</x-slot>
            @forelse ($history as $update)
                <div class="flex flex-col gap-2 py-3" wire:key="update-{{ $update->id }}">
                    <div class="flex flex-wrap items-center gap-3">
                        <x-filament::badge :color="$labels[$update->status][1]">{{ $labels[$update->status][0] }}</x-filament::badge>
                        <span>{{ $update->from_label ? "{$update->from_label} → " : '' }}{{ $update->to_label }}</span>
                        <span class="text-sm text-gray-500">{{ $update->created_at->diffForHumans() }}</span>
                        @if ($update->is($latest))
                            @if (in_array($update->status, [PackUpdate::FAILED, PackUpdate::ROLLED_BACK, PackUpdate::ROLLBACK_FAILED], true))
                                {{ ($this->updateNowAction)(['update' => $update->id]) }}
                            @endif
                            @if (in_array($update->status, [PackUpdate::SUCCEEDED, PackUpdate::ROLLBACK_FAILED], true) && $update->backup)
                                {{ ($this->undoAction)(['update' => $update->id]) }}
                            @endif
                        @endif
                    </div>
                    @if ($update->error)
                        <p class="text-sm">{{ $update->error }}</p>
                    @endif
                    @if ($update->log)
                        <details class="text-sm">
                            <summary>Log</summary>
                            <pre class="overflow-x-auto whitespace-pre-wrap">{{ implode("\n", $update->log) }}</pre>
                        </details>
                    @endif
                </div>
            @empty
                No updates yet.
            @endforelse
        </x-filament::section>
    </div>

    <x-filament-actions::modals />
</x-filament-panels::page>
