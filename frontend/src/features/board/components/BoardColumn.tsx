import { useEffect, useMemo, useRef, useState } from "react";
import type { ReactNode } from "react";
import { useDroppable } from "@dnd-kit/core";
import { AxiosError } from "axios";
import { useQuery } from "@tanstack/react-query";
import {
  ArrowUpDown,
  Check,
  Inbox,
  MoreHorizontal,
  Pencil,
  Trash2,
} from "lucide-react";
import {
  SortableContext,
  verticalListSortingStrategy,
} from "@dnd-kit/sortable";

import { Board } from "../types";
import { sortCardsByDate, type BoardCardSort } from "../utils/cardSort";
import { AssignTarget, Card, User } from "@/features/card/types";

import CardItem from "@/features/card/components/CardItem";
import MemberSection from "@/features/card/components/sections/MemberSection";
import EmptyState from "@/components/ui/EmptyState";
import { useLanguage } from "@/context/LanguageContext";

import { createCard, getBoardMemberCandidates } from "@/features/card/api/card.api";

type Priority = "low" | "medium" | "high" | "urgent";

type Props = {
  board: Board;
  onCardCreated?: () => void | Promise<unknown>;
  onRefresh?: () => void | Promise<unknown>;
  onOpenCard?: (card: Card) => void;
  moveTargets?: Array<{ id: string; name: string }>;
  onMoveCard?: (card: Card, boardId: string) => Promise<void>;
  onEdit?: () => void;
  onDelete?: () => void;
  emptyMessage?: string;
  dragHandle?: ReactNode;
  /**
   * Layout kompak (HP/tablet): kolom mengisi lebar penuh dan scroll vertikal
   * dipegang parent, bukan di dalam kolom.
   */
  fullWidth?: boolean;
  /** Nonaktifkan drag card, mis. saat kolom diurutkan berdasarkan tanggal. */
  disableCardDrag?: boolean;
  /** Urutan tampilan card di kolom ini. */
  cardSort?: BoardCardSort;
  onCardSortChange?: (sort: BoardCardSort) => void;
  /**
   * Pemilik campaign (bila bukan pembuat card). Dipakai sebagai saran satu
   * klik agar card yang dibuat admin di board anggota tidak berakhir tanpa
   * assignee.
   */
  suggestedAssignee?: { id: string; name: string } | null;
};

const priorities = [
  { value: "low", label: "Rendah", labelEn: "Low", color: "bg-priority-low-dot" },
  { value: "medium", label: "Normal", labelEn: "Medium", color: "bg-priority-medium-dot" },
  { value: "high", label: "Tinggi", labelEn: "High", color: "bg-priority-high-dot" },
  { value: "urgent", label: "Urgent", labelEn: "Urgent", color: "bg-priority-urgent-dot" },
];

const PRIORITY_CONFIG: Record<
  Priority,
  { label: string; labelEn: string; dot: string }
> = {
  low: { label: "Rendah", labelEn: "Low", dot: "bg-priority-low-dot" },
  medium: { label: "Normal", labelEn: "Medium", dot: "bg-priority-medium-dot" },
  high: { label: "Tinggi", labelEn: "High", dot: "bg-priority-high-dot" },
  urgent: { label: "Urgent", labelEn: "Urgent", dot: "bg-priority-urgent-dot" },
};

const SORT_OPTIONS: Array<{
  value: BoardCardSort;
  label: string;
  labelEn: string;
}> = [
  { value: "manual", label: "Urutan manual", labelEn: "Manual order" },
  { value: "created_desc", label: "Terbaru dibuat", labelEn: "Newest created" },
  { value: "updated_desc", label: "Terbaru diubah", labelEn: "Newest updated" },
];

export default function BoardColumn({
  board,
  onCardCreated,
  onRefresh,
  onOpenCard,
  moveTargets,
  onMoveCard,
  onEdit,
  onDelete,
  emptyMessage,
  dragHandle,
  suggestedAssignee,
  disableCardDrag = false,
  cardSort = "manual",
  onCardSortChange,
  fullWidth = false,
}: Props) {
  const { t } = useLanguage();
  const displayedCards = useMemo(
    () => sortCardsByDate(board.cards, cardSort),
    [board.cards, cardSort],
  );
  const { setNodeRef, isOver } = useDroppable({ id: board.id });

  const [isAdding, setIsAdding] = useState<boolean>(false);
  const [loading, setLoading] = useState<boolean>(false);
  const [error, setError] = useState<string | null>(null);

  const [title, setTitle] = useState<string>("");
  const [priority, setPriority] = useState<Priority>("medium");
  const [openPriority, setOpenPriority] = useState<boolean>(false);
  const [dueDate, setDueDate] = useState<string>("");

  const [assignees, setAssignees] = useState<string[]>([]);
  const [assigneeTargets, setAssigneeTargets] = useState<Record<string, AssignTarget>>({});
  const [memberSearch, setMemberSearch] = useState<string>("");
  const [showMembers, setShowMembers] = useState<boolean>(false);

  // Kandidat member diambil per-board (sumber identik dengan card tool),
  // bukan daftar user global — supaya pencarian nama selalu menemukan user
  // lintas divisi seperti di card tool.
  const { data: users = [] } = useQuery<User[]>({
    queryKey: ["board-member-candidates", board.id],
    queryFn: () => getBoardMemberCandidates(board.id),
    enabled: showMembers,
    staleTime: 30_000,
  });

  // REFS
  const menuRef = useRef<HTMLDivElement>(null);
  const priorityRef = useRef<HTMLDivElement>(null);
  const dateInputRef = useRef<HTMLInputElement>(null);

  // MENU OPTIONS DROPDOWN
  const [menuOpen, setMenuOpen] = useState<boolean>(false);

  // Close Column Menu on Click Outside / Esc
  useEffect(() => {
    if (!menuOpen) return;

    const handleClickOutside = (e: MouseEvent) => {
      if (menuRef.current && !menuRef.current.contains(e.target as Node)) {
        setMenuOpen(false);
      }
    };

    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === "Escape") setMenuOpen(false);
    };

    document.addEventListener("mousedown", handleClickOutside);
    window.addEventListener("keydown", handleKeyDown);

    return () => {
      document.removeEventListener("mousedown", handleClickOutside);
      window.removeEventListener("keydown", handleKeyDown);
    };
  }, [menuOpen]);

  // Close Priority Dropdown on Click Outside / Esc
  useEffect(() => {
    if (!openPriority) return;

    const handleClickOutside = (e: MouseEvent) => {
      if (priorityRef.current && !priorityRef.current.contains(e.target as Node)) {
        setOpenPriority(false);
      }
    };

    const handleKeyDown = (e: KeyboardEvent) => {
      if (e.key === "Escape") setOpenPriority(false);
    };

    document.addEventListener("mousedown", handleClickOutside);
    window.addEventListener("keydown", handleKeyDown);

    return () => {
      document.removeEventListener("mousedown", handleClickOutside);
      window.removeEventListener("keydown", handleKeyDown);
    };
  }, [openPriority]);

  const selectedUsers = useMemo<User[]>(
    () => users.filter((u) => assignees.includes(u.id)),
    [users, assignees]
  );

  const handleAssign = (userId: string): void => {
    setAssignees((prev) => (prev.includes(userId) ? prev : [...prev, userId]));
  };

  const handleTargetChange = (userId: string, target: AssignTarget | null): void => {
    setAssigneeTargets((prev) => {
      if (!target || (!target.campaignId && !target.createName && !target.forceInbox)) {
        const { [userId]: _removed, ...rest } = prev;
        void _removed;
        return rest;
      }
      return { ...prev, [userId]: target };
    });
  };

  const handleUnassign = (userId: string): void => {
    setAssignees((prev) => prev.filter((id) => id !== userId));
    handleTargetChange(userId, null);
  };

  const resetForm = (): void => {
    setTitle("");
    setPriority("medium");
    setOpenPriority(false);
    setDueDate("");
    setAssignees([]);
    setAssigneeTargets({});
    setMemberSearch("");
    setShowMembers(false);
    setError(null);
  };

  const handleCreate = async (): Promise<void> => {
    if (!title.trim()) {
      setError(t("Judul task tidak boleh kosong.", "Task title is required."));
      return;
    }

    try {
      setLoading(true);
      setError(null);

      await createCard(board.id, {
        title: title.trim(),
        priority,
        due_date: dueDate ? `${dueDate.replace("T", " ")}:00` : undefined,
        assignees: assignees.length ? assignees : undefined,
        assignee_targets: Object.fromEntries(
          Object.entries(assigneeTargets)
            .filter(([, target]) => target.campaignId)
            .map(([userId, target]) => [userId, target.campaignId as string]),
        ),
        create_campaigns: Object.fromEntries(
          Object.entries(assigneeTargets)
            .filter(([, target]) => target.createName)
            .map(([userId, target]) => [userId, target.createName as string]),
        ),
        force_inbox: Object.entries(assigneeTargets)
          .filter(([, target]) => target.forceInbox)
          .map(([userId]) => userId),
      });

      resetForm();
      setIsAdding(false);

      if (onCardCreated) {
        await onCardCreated();
      } else {
        await onRefresh?.();
      }
    } catch (err: unknown) {
      let message = t("Gagal membuat task baru.", "Failed to create task.");
      if (err instanceof AxiosError) {
        const serverMessage = err.response?.data?.message;
        message =
          typeof serverMessage === "string" && serverMessage.trim().length > 0
            ? serverMessage
            : message;
      } else if (err instanceof Error) {
        message = err.message;
      }
      console.error("Create card failed:", message);
      setError(message);
    } finally {
      setLoading(false);
    }
  };

  const handleTextareaKeyDown = (e: React.KeyboardEvent<HTMLTextAreaElement>) => {
    if (e.key === "Enter" && !e.shiftKey) {
      e.preventDefault();
      handleCreate();
    }
    if (e.key === "Escape") {
      resetForm();
      setIsAdding(false);
    }
  };

  const handleOpenDatePicker = () => {
    if (dateInputRef.current && "showPicker" in dateInputRef.current) {
      try {
        dateInputRef.current.showPicker();
      } catch {
        dateInputRef.current.focus();
      }
    }
  };

  return (
    <div
      ref={setNodeRef}
      className={`flex max-h-none w-full shrink-0 flex-col rounded-panel border transition-colors duration-200 ${
        fullWidth ? "max-w-none" : "md:h-full md:w-[300px]"
      } ${
        isOver
          ? "border-accent/40 bg-accent-soft/40 ring-2 ring-accent/10"
          : "border-line/80 bg-surface-muted/50 hover:border-line-strong"
      }`}
    >
      {/* HEADER COLUMN */}
      <div className="flex shrink-0 items-center justify-between px-3.5 py-3">
        <div className="flex min-w-0 items-center gap-2.5">
          {dragHandle}
          {board.color && (
            <span
              className="h-2.5 w-2.5 shrink-0 rounded-full"
              style={{ backgroundColor: board.color }}
            />
          )}
          <h3 className="truncate text-[13px] font-semibold tracking-[-0.01em] text-fg">
            {board.name}
          </h3>
        </div>

        <div className="flex shrink-0 items-center gap-1">
          <span className="rounded-full px-2 py-0.5 text-[11px] font-medium tabular-nums text-fg-subtle">
            {board.cards.length}
          </span>

          {cardSort !== "manual" ? (
            <span
              title={
                cardSort === "created_desc"
                  ? t(
                      "Diurutkan: terbaru dibuat. Pilih Urutan manual untuk menggeser card.",
                      "Sorted: newest created. Choose Manual order to drag cards.",
                    )
                  : t(
                      "Diurutkan: terbaru diubah. Pilih Urutan manual untuk menggeser card.",
                      "Sorted: newest updated. Choose Manual order to drag cards.",
                    )
              }
              className="inline-flex items-center gap-1 rounded-full bg-accent-soft px-1.5 py-0.5 text-[10px] font-medium text-accent"
            >
              <ArrowUpDown className="h-3 w-3" aria-hidden="true" />
              {cardSort === "created_desc"
                ? t("Terbaru", "Newest")
                : t("Diubah", "Edited")}
            </span>
          ) : null}

          {(onEdit || onDelete || onCardSortChange) && (
            <div ref={menuRef} className="relative">
              <button
                type="button"
                onClick={() => setMenuOpen((v) => !v)}
                aria-label={t("Aksi kolom {name}", "Column actions for {name}", {
                  name: board.name,
                })}
                aria-haspopup="menu"
                aria-expanded={menuOpen}
                className="flex h-11 w-11 items-center justify-center rounded-control text-fg-subtle transition-colors hover:bg-surface-muted hover:text-fg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/30 md:h-9 md:w-9"
              >
                <MoreHorizontal className="h-4 w-4" aria-hidden="true" />
              </button>

              {menuOpen && (
                <div
                  role="menu"
                  className="absolute right-0 top-full z-30 mt-1 w-44 overflow-hidden rounded-card border border-line bg-surface p-1 shadow-e2"
                >
                  {onCardSortChange ? (
                    <div className="mb-1 border-b border-line pb-1">
                      <p className="flex items-center gap-2 px-2.5 py-1.5 text-[10px] font-semibold uppercase tracking-wide text-fg-subtle">
                        <ArrowUpDown
                          className="h-3.5 w-3.5"
                          aria-hidden="true"
                        />
                        {t("Urutkan", "Sort")}
                      </p>

                      {SORT_OPTIONS.map((option) => {
                        const isActive = cardSort === option.value;

                        return (
                          <button
                            key={option.value}
                            type="button"
                            role="menuitemradio"
                            aria-checked={isActive}
                            onClick={() => {
                              setMenuOpen(false);
                              onCardSortChange(option.value);
                            }}
                            className={`flex w-full items-center gap-2 rounded-[7px] px-2.5 py-2 text-left text-xs font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/40 ${
                              isActive
                                ? "bg-accent-soft text-accent"
                                : "text-fg-muted hover:bg-surface-muted hover:text-fg"
                            }`}
                          >
                            <span className="min-w-0 flex-1 truncate">
                              {t(option.label, option.labelEn)}
                            </span>
                            {isActive ? (
                              <Check
                                className="h-3.5 w-3.5 shrink-0"
                                aria-hidden="true"
                              />
                            ) : null}
                          </button>
                        );
                      })}
                    </div>
                  ) : null}

                  {onEdit && (
                    <button
                      type="button"
                      role="menuitem"
                      onClick={() => {
                        setMenuOpen(false);
                        onEdit();
                      }}
                      className="flex w-full items-center gap-2.5 rounded-[7px] px-2.5 py-2 text-left text-xs font-medium text-fg-muted transition-colors hover:bg-surface-muted hover:text-fg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/40"
                    >
                      <Pencil
                        className="h-3.5 w-3.5 text-fg-subtle"
                        aria-hidden="true"
                      />
                      {t("Edit kolom", "Edit column")}
                    </button>
                  )}

                  {onDelete && (
                    <button
                      type="button"
                      role="menuitem"
                      onClick={() => {
                        setMenuOpen(false);
                        onDelete();
                      }}
                      className="flex w-full items-center gap-2.5 rounded-[7px] px-2.5 py-2 text-left text-xs font-medium text-danger transition-colors hover:bg-danger-soft focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-danger/30"
                    >
                      <Trash2 className="h-3.5 w-3.5" aria-hidden="true" />
                      {t("Hapus kolom", "Delete column")}
                    </button>
                  )}
                </div>
              )}
            </div>
          )}
        </div>
      </div>

      {/* CREATE TASK AREA */}
      <div className="shrink-0 px-3 pb-3">
        {!isAdding ? (
          <button
            type="button"
            onClick={() => setIsAdding(true)}
            className="group flex min-h-11 w-full items-center gap-2 rounded-control px-2.5 py-2 text-[13px] font-medium text-fg-muted transition-colors duration-150 hover:bg-surface hover:text-fg focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/30 md:min-h-9"
          >
            <span className="flex h-5 w-5 items-center justify-center rounded-md bg-surface text-fg-subtle shadow-e1 transition-colors group-hover:text-accent">
              <svg
                className="h-3.5 w-3.5"
                fill="none"
                viewBox="0 0 24 24"
                stroke="currentColor"
                strokeWidth={2}
                aria-hidden="true"
              >
                <path strokeLinecap="round" strokeLinejoin="round" d="M12 4v16m8-8H4" />
              </svg>
            </span>
            <span>{t("Tambah task", "Add task")}</span>
          </button>
        ) : (
          <div className="flex flex-col rounded-card border border-line bg-surface shadow-e2">
            {/* TOP FORM HEADER */}
            <div className="flex items-center justify-between border-b border-line px-3 py-2">
              <span className="text-[11px] font-medium text-fg-subtle">
                {t("Task baru", "New task")}
              </span>

              <div className="flex items-center gap-1.5">
                <button
                  type="button"
                  onClick={() => {
                    resetForm();
                    setIsAdding(false);
                  }}
                  className="min-h-9 rounded-control px-2.5 py-1 text-xs font-medium text-fg-muted transition-colors hover:bg-surface-muted hover:text-fg md:min-h-0"
                >
                  {t("Batal", "Cancel")}
                </button>

                <button
                  type="button"
                  onClick={handleCreate}
                  disabled={loading || !title.trim()}
                  className="flex min-h-9 items-center gap-1.5 rounded-control bg-accent px-3 py-1 text-xs font-medium text-accent-fg transition-colors hover:bg-accent-strong disabled:cursor-not-allowed disabled:bg-surface-muted disabled:text-fg-subtle md:min-h-0"
                >
                  {loading && (
                    <svg className="h-3 w-3 animate-spin motion-reduce:animate-none" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                      <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
                      <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" />
                    </svg>
                  )}
                  {loading
                    ? t("Menyimpan...", "Saving...")
                    : t("Buat task", "Create task")}
                </button>
              </div>
            </div>

            {/* TITLE TEXTAREA */}
            <div className="p-3 pb-2">
              <textarea
                value={title}
                onChange={(e) => {
                  setTitle(e.target.value);
                  if (error) setError(null);
                }}
                onKeyDown={handleTextareaKeyDown}
                placeholder={t(
                  "Apa yang ingin dikerjakan?",
                  "What needs to be done?",
                )}
                rows={2}
                autoFocus
                className="w-full resize-none border-0 bg-transparent p-0 text-sm font-medium text-fg placeholder:font-normal placeholder:text-fg-subtle focus:outline-none focus:ring-0"
              />
            </div>

            {/* CONTROLS (Due Date, Priority, Assignee) */}
            <div className="flex flex-wrap items-center gap-2 px-3 pb-3">
              {/* DATE PICKER */}
              <div
                onClick={handleOpenDatePicker}
                className="relative flex h-11 flex-1 cursor-pointer items-center rounded-control border border-line bg-surface-muted/60 px-2.5 transition-colors hover:border-line-strong hover:bg-surface-muted md:h-8 md:flex-none"
              >
                <svg
                  className="mr-1.5 h-3.5 w-3.5 shrink-0 text-fg-subtle"
                  fill="none"
                  viewBox="0 0 24 24"
                  stroke="currentColor"
                  strokeWidth={2}
                >
                  <path
                    strokeLinecap="round"
                    strokeLinejoin="round"
                    d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"
                  />
                </svg>
                <input
                  ref={dateInputRef}
                  type="datetime-local"
                  value={dueDate}
                  onChange={(e) => setDueDate(e.target.value)}
                  className="w-full cursor-pointer bg-transparent text-xs font-medium text-fg outline-none [&::-webkit-calendar-picker-indicator]:hidden"
                />
              </div>

              {/* PRIORITY SELECTOR */}
              <div ref={priorityRef} className="relative">
                <button
                  type="button"
                  onClick={() => setOpenPriority((v) => !v)}
                  className="flex h-11 items-center justify-between gap-2 rounded-control border border-line bg-surface-muted/60 px-2.5 text-xs font-medium text-fg transition-colors hover:border-line-strong hover:bg-surface-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 md:h-8"
                >
                  <div className="flex items-center gap-1.5">
                    <span className={`h-2 w-2 rounded-full ${PRIORITY_CONFIG[priority].dot}`} />
                    <span className="capitalize">
                      {t(
                        PRIORITY_CONFIG[priority].label,
                        PRIORITY_CONFIG[priority].labelEn,
                      )}
                    </span>
                  </div>
                  <svg
                    className={`h-3.5 w-3.5 text-fg-subtle transition-transform duration-200 ${
                      openPriority ? "rotate-180" : ""
                    }`}
                    fill="none"
                    stroke="currentColor"
                    viewBox="0 0 24 24"
                    strokeWidth={2}
                  >
                    <path strokeLinecap="round" strokeLinejoin="round" d="M19 9l-7 7-7-7" />
                  </svg>
                </button>

                {openPriority && (
                  <div className="absolute left-0 top-full z-50 mt-1 w-36 overflow-hidden rounded-card border border-line bg-surface p-1 shadow-e2 animate-in fade-in zoom-in-95 duration-150">
                    {priorities.map((item) => (
                      <button
                        key={item.value}
                        type="button"
                        onClick={() => {
                          setPriority(item.value as Priority);
                          setOpenPriority(false);
                        }}
                        className={`flex w-full items-center justify-between rounded-control px-2.5 py-1.5 text-left text-xs transition-colors ${
                          priority === item.value
                            ? "bg-accent-soft font-medium text-accent"
                            : "font-medium text-fg-muted hover:bg-surface-muted"
                        }`}
                      >
                        <div className="flex items-center gap-2">
                          <span className={`h-2 w-2 rounded-full ${item.color}`} />
                          <span>{t(item.label, item.labelEn)}</span>
                        </div>

                        {priority === item.value && (
                          <svg
                            className="h-3.5 w-3.5 text-accent"
                            fill="none"
                            stroke="currentColor"
                            viewBox="0 0 24 24"
                            strokeWidth={2.5}
                          >
                            <path strokeLinecap="round" strokeLinejoin="round" d="M5 13l4 4L19 7" />
                          </svg>
                        )}
                      </button>
                    ))}
                  </div>
                )}
              </div>

              {/* ASSIGNEE BUTTON */}
              <button
                type="button"
                onClick={() => setShowMembers((v) => !v)}
                className={`flex h-11 items-center gap-1.5 rounded-control border px-2.5 text-xs font-medium transition-colors md:h-8 ${
                  showMembers || selectedUsers.length > 0
                    ? "border-accent/25 bg-accent-soft text-accent hover:bg-accent-soft/70"
                    : "border-line bg-surface-muted/60 text-fg-muted hover:border-line-strong hover:bg-surface-muted"
                }`}
              >
                <svg
                  className="h-3.5 w-3.5"
                  fill="none"
                  viewBox="0 0 24 24"
                  stroke="currentColor"
                  strokeWidth={2}
                >
                  <path
                    strokeLinecap="round"
                    strokeLinejoin="round"
                    d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"
                  />
                </svg>
                <span>{t("Anggota", "Members")}</span>
                {selectedUsers.length > 0 && (
                  <span className="ml-0.5 rounded-full bg-accent/15 px-1.5 py-0.2 text-[10px] font-semibold text-accent">
                    {selectedUsers.length}
                  </span>
                )}
              </button>
            </div>

            {/* SARAN PEMILIK CAMPAIGN */}
            {suggestedAssignee && assignees.length === 0 ? (
              <div className="border-t border-warning/15 bg-warning-soft/60 px-3 py-2">
                <button
                  type="button"
                  onClick={() => handleAssign(suggestedAssignee.id)}
                  className="w-full rounded-control border border-warning/25 bg-warning-soft px-2.5 py-1.5 text-left text-[11px] font-medium text-warning transition-colors hover:bg-warning-soft/70"
                >
                  {t("Tugaskan ke {name}?", "Assign to {name}?", {
                    name: suggestedAssignee.name,
                  })}
                  <span className="ml-1 font-normal text-warning/80">
                    {t("(pemilik campaign)", "(campaign owner)")}
                  </span>
                </button>
              </div>
            ) : null}

            {/* PREVIEW ASSIGNED AVATARS */}
            {selectedUsers.length > 0 && (
              <div className="flex items-center gap-2 border-t border-line bg-surface-muted/40 px-3 py-2">
                <div className="flex -space-x-2 overflow-hidden">
                  {selectedUsers.map((user) => (
                    <div
                      key={user.id}
                      className="flex h-6 w-6 items-center justify-center rounded-full border-2 border-surface bg-accent-soft text-[10px] font-semibold text-accent shadow-e1"
                      title={user.name}
                    >
                      {user.name.charAt(0).toUpperCase()}
                    </div>
                  ))}
                </div>
                <span className="text-[11px] font-medium text-fg-muted">
                  {t("{count} ditugaskan", "{count} assigned", {
                    count: selectedUsers.length,
                  })}
                </span>
              </div>
            )}

            {/* ERROR MESSAGE */}
            {error && (
              <div
                role="alert"
                className="border-t border-danger/15 bg-danger-soft px-3 py-1.5 text-[11px] font-medium text-danger"
              >
                {error}
              </div>
            )}

            {/* EXPANDABLE MEMBER SELECTION */}
            {showMembers && (
              <div className="max-h-52 overflow-y-auto border-t border-line bg-surface-muted/40 p-3">
                <MemberSection
                  boardId={board.id}
                  users={users}
                  memberSearch={memberSearch}
                  setMemberSearch={setMemberSearch}
                  assignees={selectedUsers}
                  handleAssign={handleAssign}
                  handleUnassign={handleUnassign}
                  assigneeTargets={assigneeTargets}
                  onTargetChange={handleTargetChange}
                />
              </div>
            )}
          </div>
        )}
      </div>

      {/* CARDS CONTAINER (SCROLLABLE) */}
      <div className="custom-scrollbar flex-none overflow-visible px-3 pb-2 md:min-h-0 md:flex-1 md:overflow-y-auto">
        <SortableContext
          items={displayedCards.map((c) => c.id)}
          strategy={verticalListSortingStrategy}
        >
          <div className="min-h-[80px] space-y-2">
            {displayedCards.length === 0 && !isAdding && (
              <EmptyState
                compact
                icon={Inbox}
                title={emptyMessage ?? t("Belum ada task", "No tasks yet")}
                description={t(
                  "Tarik kartu ke sini atau buat task baru.",
                  "Drag a card here or create a new task.",
                )}
              />
            )}

            {displayedCards.map((card) => (
              <CardItem
                key={card.id}
                card={card}
                onRefresh={onRefresh}
                onOpen={onOpenCard}
                moveTargets={moveTargets}
                onMove={onMoveCard}
                disableDrag={disableCardDrag || cardSort !== "manual"}
              />
            ))}
          </div>
        </SortableContext>
      </div>
    </div>
  );
}
