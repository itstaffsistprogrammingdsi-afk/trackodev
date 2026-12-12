import { CSS } from "@dnd-kit/utilities";
import { useSortable } from "@dnd-kit/sortable";
import { GripVertical, LockKeyhole } from "lucide-react";

import { Card } from "@/features/card/types";
import BoardColumn from "./BoardColumn";
import { Board } from "../types";
import type { BoardCardSort } from "../utils/cardSort";
import { getBoardSortableId, isBoardOrderLocked } from "../utils/boardOrder";
import { useLanguage } from "@/context/LanguageContext";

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
  disableDrag?: boolean;
  disableCardDrag?: boolean;
  cardSort?: BoardCardSort;
  onCardSortChange?: (sort: BoardCardSort) => void;
  fullWidth?: boolean;
  suggestedAssignee?: { id: string; name: string } | null;
};

export default function SortableBoardColumn({
  board,
  disableDrag = false,
  disableCardDrag = false,
  fullWidth = false,
  ...columnProps
}: Props) {
  const { t } = useLanguage();
  const isLocked = isBoardOrderLocked(board);
  const {
    attributes,
    listeners,
    setNodeRef,
    transform,
    transition,
    isDragging,
  } = useSortable({
    id: getBoardSortableId(board.id),
    data: { entityType: "board", board },
    disabled: isLocked || disableDrag,
  });

  return (
    <div
      ref={setNodeRef}
      style={{ transform: CSS.Transform.toString(transform), transition }}
      className={`${
        fullWidth
          ? "w-full max-w-none"
          : "w-[85vw] max-w-[300px] shrink-0 sm:w-[300px] sm:max-w-none md:h-full"
      } ${
        isDragging ? "z-20 opacity-40" : ""
      }`}
    >
      <BoardColumn
        board={board}
        {...columnProps}
        disableCardDrag={disableCardDrag}
        fullWidth={fullWidth}
        dragHandle={
          disableDrag ? undefined : isLocked ? (
            <span
              title={t("Posisi column ini dikunci", "This column's position is locked")}
              aria-label={t(
                "Column {name} tidak dapat dipindahkan",
                "Column {name} cannot be moved",
                { name: board.name },
              )}
              className="inline-flex h-7 w-7 shrink-0 items-center justify-center rounded-control text-fg-subtle"
            >
              <LockKeyhole size={14} />
            </span>
          ) : (
            <button
              type="button"
              {...attributes}
              {...listeners}
              aria-label={t(
                "Pindahkan column {name}",
                "Move column {name}",
                { name: board.name },
              )}
              title={t(
                "Geser untuk memindahkan column",
                "Drag to move column",
              )}
              className="inline-flex h-7 w-7 shrink-0 cursor-grab touch-none items-center justify-center rounded-control text-fg-subtle transition-colors hover:bg-surface-muted hover:text-fg active:cursor-grabbing focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/30"
            >
              <GripVertical size={16} />
            </button>
          )
        }
      />
    </div>
  );
}
