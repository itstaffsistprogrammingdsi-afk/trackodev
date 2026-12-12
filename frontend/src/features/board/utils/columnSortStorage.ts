import type { BoardCardSort } from "./cardSort";

const STORAGE_PREFIX = "tracko:board-column-sort:";

const SORT_VALUES: BoardCardSort[] = [
  "manual",
  "created_desc",
  "updated_desc",
];

const isBoardCardSort = (value: unknown): value is BoardCardSort =>
  typeof value === "string" &&
  SORT_VALUES.includes(value as BoardCardSort);

const getStorageKey = (campaignId: string): string =>
  `${STORAGE_PREFIX}${campaignId}`;

export const readColumnSorts = (
  campaignId: string,
): Record<string, BoardCardSort> => {
  if (!campaignId || typeof window === "undefined") return {};

  try {
    const raw = window.localStorage.getItem(getStorageKey(campaignId));
    if (!raw) return {};

    const parsed: unknown = JSON.parse(raw);
    if (!parsed || typeof parsed !== "object" || Array.isArray(parsed)) {
      return {};
    }

    return Object.fromEntries(
      Object.entries(parsed as Record<string, unknown>).filter(
        ([, value]) => isBoardCardSort(value),
      ),
    ) as Record<string, BoardCardSort>;
  } catch {
    return {};
  }
};

export const saveColumnSorts = (
  campaignId: string,
  sorts: Record<string, BoardCardSort>,
): void => {
  if (!campaignId || typeof window === "undefined") return;

  const persisted = Object.fromEntries(
    Object.entries(sorts).filter(([, sort]) => sort !== "manual"),
  );
  const key = getStorageKey(campaignId);

  try {
    if (Object.keys(persisted).length === 0) {
      window.localStorage.removeItem(key);
      return;
    }

    window.localStorage.setItem(key, JSON.stringify(persisted));
  } catch {
    // Storage can be unavailable (private mode/quota). Sorting still works
    // for the current session.
  }
};
