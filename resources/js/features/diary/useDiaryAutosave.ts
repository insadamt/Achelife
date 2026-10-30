// Serializes Diary writes and acknowledges confirmed revisions; depends on the existing JSON endpoint and optimistic conflict responses.
// Conflicts pause autosave so another editor's text cannot silently replace an unsaved draft.

import { useCallback, useEffect, useRef, useState } from 'react';

import type { DiaryContentNode, DiarySaveResult, DiarySaveState } from './types';

interface DiaryWriteConflict {
    currentRevision: number;
    savedText: string;
}

interface DiaryAutosaveOptions {
    date: string;
    editable: boolean;
    initialRevision: number;
    initialSignature: string;
    signature: string;
    initiallyModified: boolean;
    content: DiaryContentNode[];
    languageCode: string;
    mood: string | null;
    moodGroup: string | null;
    onSaved: (result: DiarySaveResult) => void;
    onSaveStateChange: (state: DiarySaveState) => void;
}

export function useDiaryAutosave(options: DiaryAutosaveOptions) {
    const [saveState, setSaveState] = useState<DiarySaveState>('idle');
    const [conflict, setConflict] = useState<DiaryWriteConflict | null>(null);
    const conflictRef = useRef<DiaryWriteConflict | null>(null);
    const confirmedRevision = useRef(options.initialRevision);
    const revision = useRef(options.initialRevision);
    const initialized = useRef(options.initiallyModified);
    const latestSignature = useRef(options.signature);
    const persistedSignature = useRef(options.initialSignature);
    const request = useRef<AbortController | null>(null);
    const inFlight = useRef<Promise<boolean> | null>(null);
    const timer = useRef<number | null>(null);
    const { onSaved, onSaveStateChange } = options;

    const changeSaveState = useCallback((state: DiarySaveState) => {
        setSaveState(state);
        onSaveStateChange(state);
    }, [onSaveStateChange]);

    const sendEntry = useCallback(async (replaceConflict: boolean) => {
        const expectedRevision = replaceConflict && conflictRef.current ? conflictRef.current.currentRevision : confirmedRevision.current;
        const submittedRevision = Math.max(revision.current, expectedRevision) + 1;
        revision.current = submittedRevision;
        const controller = new AbortController();
        request.current = controller;
        changeSaveState('saving');
        try {
            const response = await fetch(`/diary/entries/${options.date}`, {
                method: 'PUT', credentials: 'same-origin', signal: controller.signal,
                headers: {
                    Accept: 'application/json', 'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                },
                body: JSON.stringify({
                    content: options.content, language_code: options.languageCode || null,
                    mood: options.mood, mood_group: options.moodGroup,
                    client_revision: submittedRevision, expected_revision: expectedRevision,
                }),
            });
            if (response.status === 409) {
                const result: DiaryWriteConflict = await response.json();
                conflictRef.current = result;
                setConflict(result);
                changeSaveState('error');
                return false;
            }
            if (!response.ok) throw new Error('Autosave failed');
            const result = await response.json();
            if (result.entry.clientRevision !== submittedRevision) throw new Error('The submitted revision was not accepted');
            confirmedRevision.current = result.entry.clientRevision;
            persistedSignature.current = options.signature;
            conflictRef.current = null;
            setConflict(null);
            if (options.signature === latestSignature.current) changeSaveState('saved');
            onSaved({ ...result.entry, seasonPoints: result.seasonPoints });
            return true;
        } catch (error) {
            if (!(error instanceof DOMException && error.name === 'AbortError')) changeSaveState('error');
            return false;
        }
    }, [options.date, options.content, options.languageCode, options.mood, options.moodGroup, options.signature, changeSaveState, onSaved]);

    const persistEntry = useCallback(async (replaceConflict = false): Promise<boolean> => {
        if (timer.current !== null) window.clearTimeout(timer.current);
        // A superseding local edit waits for acknowledgement instead of aborting a write the server may already have committed.

        while (inFlight.current !== null) await inFlight.current;
        if (!options.editable || options.signature === persistedSignature.current) return true;
        if (conflictRef.current && !replaceConflict) return false;
        const pending = sendEntry(replaceConflict);
        inFlight.current = pending;
        try {
            return await pending;
        } finally {
            if (inFlight.current === pending) inFlight.current = null;
        }
    }, [options.editable, options.signature, sendEntry]);

    useEffect(() => {
        latestSignature.current = options.signature;
    }, [options.signature]);

    useEffect(() => {
        if (!options.editable) return;
        if (!initialized.current) {
            initialized.current = true;
            return;
        }
        timer.current = window.setTimeout(() => void persistEntry(), 700);
        return () => { if (timer.current !== null) window.clearTimeout(timer.current); };
    }, [options.editable, options.signature, persistEntry]);

    useEffect(() => {
        function warnAboutUnsavedEntry(event: BeforeUnloadEvent) {
            if (latestSignature.current === persistedSignature.current) return;
            event.preventDefault();
            event.returnValue = '';
        }
        window.addEventListener('beforeunload', warnAboutUnsavedEntry);
        return () => {
            request.current?.abort();
            window.removeEventListener('beforeunload', warnAboutUnsavedEntry);
        };
    }, []);

    return { saveState, conflict, persistEntry };
}
