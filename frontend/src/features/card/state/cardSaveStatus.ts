import { useCallback, useSyncExternalStore } from "react";

import { translate } from "@/i18n/translate";

export type CardSavePhase = "saved" | "dirty" | "saving" | "error";

export interface CardSaveSnapshot {
  phase: CardSavePhase;
  /** Jumlah request simpan yang masih berjalan. */
  pending: number;
  /** Ada perubahan lokal yang belum berhasil dikirim ke server. */
  dirty: boolean;
  error: string;
  lastSavedAt: number | null;
}

type CardId = string | number | null | undefined;

const INITIAL: CardSaveSnapshot = {
  phase: "saved",
  pending: 0,
  dirty: false,
  error: "",
  lastSavedAt: null,
};

const snapshots = new Map<string, CardSaveSnapshot>();
const listeners = new Map<string, Set<() => void>>();

function keyOf(cardId: CardId): string | null {
  if (cardId === null || cardId === undefined) return null;

  const key = String(cardId);
  return key === "" ? null : key;
}

function phaseFor(snapshot: CardSaveSnapshot): CardSavePhase {
  if (snapshot.pending > 0) return "saving";
  if (snapshot.error) return "error";
  if (snapshot.dirty) return "dirty";
  return "saved";
}

function commit(cardId: string, next: CardSaveSnapshot): void {
  const previous = snapshots.get(cardId);
  const snapshot: CardSaveSnapshot = { ...next, phase: phaseFor(next) };

  // Hindari render ulang saat status tidak benar-benar berubah (misalnya
  // markDirty dipanggil pada setiap ketikan).
  if (
    previous &&
    previous.phase === snapshot.phase &&
    previous.pending === snapshot.pending &&
    previous.dirty === snapshot.dirty &&
    previous.error === snapshot.error &&
    previous.lastSavedAt === snapshot.lastSavedAt
  ) {
    return;
  }

  snapshots.set(cardId, snapshot);
  listeners.get(cardId)?.forEach((listener) => listener());
}

function update(
  cardId: string,
  updater: (current: CardSaveSnapshot) => CardSaveSnapshot,
): void {
  commit(cardId, updater(snapshots.get(cardId) ?? INITIAL));
}

/**
 * Tandai ada perubahan lokal yang belum terkirim. Dipakai oleh autosave
 * deskripsi/due date selama jeda debounce dan saat request gagal.
 */
export function markCardDirty(cardId: CardId): void {
  const key = keyOf(cardId);
  if (!key) return;

  update(key, (current) => ({ ...current, dirty: true }));
}

export function clearCardDirty(cardId: CardId): void {
  const key = keyOf(cardId);
  if (!key) return;

  update(key, (current) => ({ ...current, dirty: false }));
}

export function beginCardSave(cardId: CardId): void {
  const key = keyOf(cardId);
  if (!key) return;

  update(key, (current) => ({
    ...current,
    pending: current.pending + 1,
    error: "",
  }));
}

export function finishCardSave(
  cardId: CardId,
  success: boolean,
  errorMessage?: string,
): void {
  const key = keyOf(cardId);
  if (!key) return;

  update(key, (current) => {
    const pending = Math.max(0, current.pending - 1);

    if (!success) {
      return {
        ...current,
        pending,
        error:
          errorMessage?.trim() ||
          translate("Perubahan gagal disimpan.", "Failed to save changes."),
      };
    }

    return {
      ...current,
      pending,
      // Error lama baru hilang setelah tidak ada request yang tersisa.
      error: pending === 0 ? "" : current.error,
      lastSavedAt: Date.now(),
    };
  });
}

/**
 * Bungkus satu operasi simpan diskrit (title, priority, member, label, brand,
 * subtask) agar status modal mengikuti hasilnya. Error tetap dilempar ulang
 * supaya pemanggil bisa menampilkan pesan spesifik di tempatnya.
 */
export async function trackCardSave<T>(
  cardId: CardId,
  operation: () => Promise<T>,
  errorMessage?: string,
): Promise<T> {
  const key = keyOf(cardId);
  if (!key) return operation();

  beginCardSave(key);

  try {
    const result = await operation();
    finishCardSave(key, true);
    return result;
  } catch (error) {
    finishCardSave(key, false, errorMessage);
    throw error;
  }
}

export function resetCardSaveStatus(cardId: CardId): void {
  const key = keyOf(cardId);
  if (!key) return;

  snapshots.set(key, INITIAL);
  listeners.get(key)?.forEach((listener) => listener());
}

export function useCardSaveStatus(cardId: CardId): CardSaveSnapshot {
  const key = keyOf(cardId);

  const subscribe = useCallback(
    (listener: () => void) => {
      if (!key) return () => {};

      let cardListeners = listeners.get(key);
      if (!cardListeners) {
        cardListeners = new Set();
        listeners.set(key, cardListeners);
      }

      cardListeners.add(listener);

      return () => {
        cardListeners.delete(listener);
        if (cardListeners.size === 0) listeners.delete(key);
      };
    },
    [key],
  );

  const getSnapshot = useCallback(
    () => (key ? snapshots.get(key) ?? INITIAL : INITIAL),
    [key],
  );

  return useSyncExternalStore(subscribe, getSnapshot, getSnapshot);
}
