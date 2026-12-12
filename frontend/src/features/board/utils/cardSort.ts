import type { Card } from "@/features/card/types";

export type BoardCardSort = "manual" | "created_desc" | "updated_desc";

const toTimestamp = (value?: string | null): number => {
  if (!value) return 0;

  const parsed = new Date(value.replace(" ", "T")).getTime();

  return Number.isNaN(parsed) ? 0 : parsed;
};

export const getCardSortTimestamp = (
  card: Card,
  sort: BoardCardSort,
): number => {
  if (sort === "updated_desc") {
    return toTimestamp(card.updated_at ?? card.created_at);
  }

  return toTimestamp(card.created_at);
};

/**
 * Urutan manual dari server dipakai sebagai tie-breaker supaya card dengan
 * timestamp yang sama tidak berpindah-pindah antar render (sort stabil).
 */
export const compareCardsByDate = (
  a: Card,
  b: Card,
  sort: BoardCardSort,
): number => {
  if (sort === "manual") return 0;

  const diff =
    getCardSortTimestamp(b, sort) - getCardSortTimestamp(a, sort);

  if (diff !== 0) return diff;

  return (a.order ?? 0) - (b.order ?? 0);
};

export const sortCardsByDate = (
  cards: Card[],
  sort: BoardCardSort,
): Card[] => {
  if (sort === "manual") return cards;

  return [...cards].sort((a, b) => compareCardsByDate(a, b, sort));
};
