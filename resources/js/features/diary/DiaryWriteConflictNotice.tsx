// Keeps the local draft visible during a save conflict; depends on the server's current revision and readable saved text.

import { Button } from '../../components/ui';

export function DiaryWriteConflictNotice({ savedText, onSaveDraft, saving }: { savedText: string; onSaveDraft: () => void; saving: boolean }) {
    return (
        <div className="mb-5 rounded-2xl border border-warning/40 bg-warning/10 p-4 text-sm" role="alert">
            <p className="font-bold">This entry changed in another editor. Your draft is still here and has not been saved.</p>
            <details className="mt-3">
                <summary className="cursor-pointer font-semibold">Review the saved version</summary>
                <p className="mt-2 max-h-48 overflow-auto whitespace-pre-wrap">{savedText || 'Empty entry'}</p>
            </details>
            <Button className="mt-3" disabled={saving} onClick={onSaveDraft} size="small">Save my draft over this version</Button>
        </div>
    );
}
