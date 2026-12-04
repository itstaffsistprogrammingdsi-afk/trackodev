import {
  useCallback,
  useEffect,
  useRef,
  useState,
  type Dispatch,
  type SetStateAction,
} from "react";

import { updateCard } from "../api/card.api";
import type { Card, UpdateCardRequest } from "../types";
import {
  beginCardSave,
  clearCardDirty,
  finishCardSave,
  markCardDirty,
} from "../state/cardSaveStatus";
import { translate } from "@/i18n/translate";

interface UseCardDescriptionResult {
  description: string;
  setDescription: Dispatch<SetStateAction<string>>;
  dueDate: string;
  setDueDate: Dispatch<SetStateAction<string>>;
  saving: boolean;
  saveError: string;
  flushPendingChanges: () => Promise<boolean>;
}

export default function useCardDescription(
  detail: Card | null,
  onUpdated?: (card: Partial<Card>) => void | Promise<void>,
): UseCardDescriptionResult {
  const [description, setDescriptionState] = useState("");
  const [dueDate, setDueDateState] = useState("");
  const [saving, setSaving] = useState(false);
  const [saveError, setSaveError] = useState("");

  const detailRef = useRef<Card | null>(detail);
  const descriptionRef = useRef("");
  const dueDateRef = useRef("");
  const descriptionDirtyRef = useRef(false);
  const dueDateDirtyRef = useRef(false);
  const saveTimerRef = useRef<globalThis.ReturnType<typeof setTimeout> | null>(null);
  const savePromiseRef = useRef<Promise<boolean> | null>(null);
  const mountedRef = useRef(true);
  const onUpdatedRef = useRef(onUpdated);

  useEffect(() => {
    onUpdatedRef.current = onUpdated;
  }, [onUpdated]);

  const persistDirtyFields = useCallback(async (): Promise<boolean> => {
    if (savePromiseRef.current) {
      await savePromiseRef.current;
      if (!descriptionDirtyRef.current && !dueDateDirtyRef.current) return true;
    }

    const currentDetail = detailRef.current;
    if (!currentDetail) return true;

    const payload: UpdateCardRequest = {};
    const savedDescription = descriptionRef.current;
    const savedDueDate = dueDateRef.current;

    if (descriptionDirtyRef.current) {
      // Hindari PUT redundan yang memicu broadcast realtime -> refetch ->
      // "refresh terus" saat nilai sebenarnya sama dengan server.
      const serverDescription = currentDetail.description ?? "";
      if (savedDescription === serverDescription) {
        descriptionDirtyRef.current = false;
      } else {
        payload.description = savedDescription;
        descriptionDirtyRef.current = false;
      }
    }
    if (dueDateDirtyRef.current) {
      const serverDueDate = currentDetail.due_date
        ? currentDetail.due_date.replace(" ", "T").slice(0, 16)
        : "";
      if (savedDueDate === serverDueDate) {
        dueDateDirtyRef.current = false;
      } else {
        payload.due_date = savedDueDate || null;
        dueDateDirtyRef.current = false;
      }
    }
    if (Object.keys(payload).length === 0) {
      clearCardDirty(currentDetail.id);
      return true;
    }

    const cardId = currentDetail.id;
    const errorMessage = translate(
      "Perubahan belum tersimpan. Periksa koneksi lalu coba lagi.",
      "Changes were not saved. Check your connection and try again.",
    );

    beginCardSave(cardId);

    const request = (async () => {
      if (mountedRef.current) {
        setSaving(true);
        setSaveError("");
      }

      try {
        const updated = await updateCard(cardId, payload);
        if (detailRef.current?.id === cardId) {
          detailRef.current = { ...detailRef.current, ...updated };
        }
        const changed: Partial<Card> = { id: cardId };
        if ("description" in payload) changed.description = payload.description;
        if ("due_date" in payload) changed.due_date = payload.due_date;

        // Kalau pengguna mengetik lagi selama request berjalan, perubahan baru
        // itu masih tertunda dan status harus tetap "Belum tersimpan".
        if (descriptionDirtyRef.current || dueDateDirtyRef.current) {
          markCardDirty(cardId);
        } else {
          clearCardDirty(cardId);
        }
        finishCardSave(cardId, true);

        try {
          await onUpdatedRef.current?.(changed);
        } catch (callbackError) {
          // Refresh parent gagal bukan berarti penyimpanan card gagal.
          console.error("FAILED CARD UPDATED CALLBACK", callbackError);
        }
        return true;
      } catch (error) {
        if (
          payload.description !== undefined &&
          descriptionRef.current === savedDescription
        ) {
          descriptionDirtyRef.current = true;
        }
        if (
          "due_date" in payload &&
          dueDateRef.current === savedDueDate
        ) {
          dueDateDirtyRef.current = true;
        }
        console.error("FAILED SAVE CARD DETAILS", error);
        markCardDirty(cardId);
        finishCardSave(cardId, false, errorMessage);
        if (mountedRef.current) {
          setSaveError(errorMessage);
        }
        return false;
      } finally {
        if (mountedRef.current) setSaving(false);
      }
    })();

    savePromiseRef.current = request;
    const result = await request;
    savePromiseRef.current = null;
    return result;
  }, []);

  const scheduleSave = useCallback(() => {
    if (saveTimerRef.current) clearTimeout(saveTimerRef.current);
    // 1200ms: cukup responsif untuk autosave, tapi tidak menembak API di
    // setiap jeda ketik singkat (yang memicu storm broadcast realtime).
    saveTimerRef.current = setTimeout(() => {
      saveTimerRef.current = null;
      void persistDirtyFields();
    }, 1200);
  }, [persistDirtyFields]);

  const setDescription: Dispatch<SetStateAction<string>> = useCallback(
    (value) => {
      const current = descriptionRef.current;
      const next = typeof value === "function" ? value(current) : value;

      if (next === current) return;

      descriptionRef.current = next;
      descriptionDirtyRef.current = true;
      setDescriptionState(next);
      markCardDirty(detailRef.current?.id);
      scheduleSave();
    },
    [scheduleSave],
  );

  const setDueDate: Dispatch<SetStateAction<string>> = useCallback(
    (value) => {
      const current = dueDateRef.current;
      const next = typeof value === "function" ? value(current) : value;

      if (next === current) return;

      dueDateRef.current = next;
      dueDateDirtyRef.current = true;
      setDueDateState(next);
      markCardDirty(detailRef.current?.id);
      scheduleSave();
    },
    [scheduleSave],
  );

  useEffect(() => {
    if (!detail) return;

    const changedCard = detailRef.current?.id !== detail.id;
    detailRef.current = detail;

    const nextDescription = detail.description || "";
    const nextDueDate = detail.due_date
      ? detail.due_date.replace(" ", "T").slice(0, 16)
      : "";

    if (changedCard || !descriptionDirtyRef.current) {
      descriptionRef.current = nextDescription;
      descriptionDirtyRef.current = false;
      setDescriptionState(nextDescription);
    }
    if (changedCard || !dueDateDirtyRef.current) {
      dueDateRef.current = nextDueDate;
      dueDateDirtyRef.current = false;
      setDueDateState(nextDueDate);
    }
  }, [detail]);

  const flushPendingChanges = useCallback(async () => {
    if (saveTimerRef.current) {
      clearTimeout(saveTimerRef.current);
      saveTimerRef.current = null;
    }
    return persistDirtyFields();
  }, [persistDirtyFields]);

  useEffect(() => {
    mountedRef.current = true;
    return () => {
      mountedRef.current = false;
      if (saveTimerRef.current) clearTimeout(saveTimerRef.current);
      if (descriptionDirtyRef.current || dueDateDirtyRef.current) {
        void persistDirtyFields();
      }
    };
  }, [persistDirtyFields]);

  return {
    description,
    setDescription,
    dueDate,
    setDueDate,
    saving,
    saveError,
    flushPendingChanges,
  };
}
