// Selects persisted Seasons for Habit and Constitution corrections; depends on Inertia navigation and server-scoped Season options.

import { router } from '@inertiajs/react';

import { SelectField } from '../../components/ui';

export function SeasonHistorySelect({ route, seasons, selectedSeasonId }: {
    route: string;
    seasons: { id: number; number: number }[];
    selectedSeasonId: number;
}) {
    return (
        <div className="mb-5 max-w-xs">
            <SelectField label="Season"
                onChange={(event) => router.get(route, { season: event.target.value }, { preserveScroll: true })}
                value={selectedSeasonId}
            >
                {seasons.map((season) => <option key={season.id} value={season.id}>Season {season.number}</option>)}
            </SelectField>
        </div>
    );
}
