import {
  useCallback,
  useMemo,
  useRef,
  useState,
  type DragEvent,
  type KeyboardEvent,
  type PointerEvent as ReactPointerEvent,
} from 'react';
import { useTheme } from '@mui/material/styles';
import { canDropInto } from './permissions';
import { fileKind, visibleRows, type TreeNode } from './tree';

/**
 * The tree itself.
 *
 * It is drawn as a flat list of rows that was computed once (`visibleRows`), not
 * as nested components that each decide whether to render their children. That
 * makes the keyboard model the obvious one — "the next row" is the next element
 * — and it keeps a 100-file project to one render pass instead of a cascade.
 *
 * Focus is a single roving tab stop: Tab enters the tree at the row the reader
 * left, and the arrows move inside it. That is the ARIA tree pattern, and it is
 * what keeps a hundred rows from becoming a hundred tab stops.
 */

export interface MenuAnchor {
  readonly path: string;
  readonly x: number;
  readonly y: number;
  readonly element: HTMLElement | null;
}

export interface FileTreeProps {
  readonly tree: readonly TreeNode[];
  readonly collapsed: ReadonlySet<string>;
  readonly selected: string | null;
  readonly activePath: string | null;
  readonly onActivate: (path: string) => void;
  readonly onToggle: (path: string) => void;
  readonly onFocusRow: (path: string) => void;
  readonly onOpenMenu: (anchor: MenuAnchor) => void;
  readonly onMove: (source: string, targetFolder: string) => void;
  readonly onRefused: (message: string) => void;
}

const MARK: Readonly<Record<string, string>> = {
  py: 'py',
  ipynb: 'nb',
  csv: 'cs',
  json: '{}',
  md: 'md',
  png: '▧',
  txt: 'tx',
  pickle: 'pk',
  array: 'np',
  file: '•',
  folder: '▸',
};

/** Long enough not to fire while a finger is still choosing a row. */
const LONG_PRESS_MS = 520;
const LONG_PRESS_SLOP_PX = 10;

export function FileTree({
  tree,
  collapsed,
  selected,
  activePath,
  onActivate,
  onToggle,
  onFocusRow,
  onOpenMenu,
  onMove,
  onRefused,
}: FileTreeProps) {
  const theme = useTheme();
  const rtl = theme.direction === 'rtl';
  const listRef = useRef<HTMLUListElement | null>(null);
  const [dragSource, setDragSource] = useState<string | null>(null);
  const [dropTarget, setDropTarget] = useState<string | null>(null);
  const press = useRef<{ timer: number; x: number; y: number; path: string } | null>(null);

  const rows = useMemo(() => visibleRows(tree, collapsed), [tree, collapsed]);

  const activeIndex = useMemo(() => {
    if (activePath === null) return 0;
    const found = rows.findIndex((row) => row.node.path === activePath);
    return found === -1 ? 0 : found;
  }, [rows, activePath]);

  const rowElement = useCallback((index: number): HTMLElement | null => {
    const list = listRef.current;
    if (list === null) return null;
    const items = list.querySelectorAll<HTMLElement>('[role="treeitem"]');
    return items[index] ?? null;
  }, []);

  const focusIndex = useCallback(
    (index: number): void => {
      const row = rows[index];
      if (row === undefined) return;
      onFocusRow(row.node.path);
      rowElement(index)?.focus();
    },
    [rows, onFocusRow, rowElement],
  );

  const openMenuAtRow = useCallback(
    (index: number, x: number, y: number): void => {
      const row = rows[index];
      if (row === undefined) return;
      onOpenMenu({ path: row.node.path, x, y, element: rowElement(index) });
    },
    [rows, onOpenMenu, rowElement],
  );

  const onKeyDown = (event: KeyboardEvent<HTMLUListElement>): void => {
    const row = rows[activeIndex];
    if (row === undefined) return;
    // In a right-to-left tree the branch opens toward the reading start, so the
    // key that opens it is the mirrored one. This is the ARIA pattern's own rule
    // for RTL, not an invention: the arrows follow the layout.
    const expandKey = rtl ? 'ArrowLeft' : 'ArrowRight';
    const collapseKey = rtl ? 'ArrowRight' : 'ArrowLeft';

    switch (event.key) {
      case 'ArrowDown':
        event.preventDefault();
        focusIndex(Math.min(rows.length - 1, activeIndex + 1));
        return;
      case 'ArrowUp':
        event.preventDefault();
        focusIndex(Math.max(0, activeIndex - 1));
        return;
      case 'Home':
        event.preventDefault();
        focusIndex(0);
        return;
      case 'End':
        event.preventDefault();
        focusIndex(rows.length - 1);
        return;
      case expandKey:
        event.preventDefault();
        if (row.node.kind !== 'directory') return;
        if (!row.expanded) onToggle(row.node.path);
        else focusIndex(activeIndex + 1);
        return;
      case collapseKey:
        event.preventDefault();
        if (row.node.kind !== 'directory') return;
        if (row.expanded) onToggle(row.node.path);
        else {
          const parent = row.node.path.slice(0, Math.max(0, row.node.path.lastIndexOf('/')));
          const parentIndex = rows.findIndex((candidate) => candidate.node.path === parent);
          if (parentIndex !== -1) focusIndex(parentIndex);
        }
        return;
      case 'Enter':
      case ' ':
        event.preventDefault();
        onActivate(row.node.path);
        return;
      case 'ContextMenu':
        event.preventDefault();
        {
          const element = rowElement(activeIndex);
          const box = element?.getBoundingClientRect();
          openMenuAtRow(activeIndex, box?.left ?? 0, box?.bottom ?? 0);
        }
        return;
      default:
        // Shift+F10 is the keyboard equivalent of a right click on every
        // platform that has no Menu key.
        if (event.key === 'F10' && event.shiftKey) {
          event.preventDefault();
          const element = rowElement(activeIndex);
          const box = element?.getBoundingClientRect();
          openMenuAtRow(activeIndex, box?.left ?? 0, box?.bottom ?? 0);
        }
    }
  };

  const startPress = (event: ReactPointerEvent<HTMLElement>, path: string): void => {
    if (event.pointerType === 'mouse' || event.button !== 0) return;
    const { clientX, clientY } = event;
    const timer = window.setTimeout(() => {
      press.current = null;
      onOpenMenu({ path, x: clientX, y: clientY, element: null });
    }, LONG_PRESS_MS);
    press.current = { timer, x: clientX, y: clientY, path };
  };

  const endPress = (): void => {
    const current = press.current;
    if (current === null) return;
    window.clearTimeout(current.timer);
    press.current = null;
  };

  const movePress = (event: ReactPointerEvent<HTMLElement>): void => {
    const current = press.current;
    if (current === null) return;
    if (Math.abs(event.clientX - current.x) > LONG_PRESS_SLOP_PX || Math.abs(event.clientY - current.y) > LONG_PRESS_SLOP_PX) {
      endPress();
    }
  };

  const handleDrop = (event: DragEvent<HTMLElement>, folder: string): void => {
    event.preventDefault();
    setDropTarget(null);
    const source = dragSource ?? event.dataTransfer.getData('text/plain');
    setDragSource(null);
    if (source === '') return;
    if (!canDropInto(source, folder)) {
      // The server refuses this move too; saying so here saves a round trip and
      // explains the refusal at the moment the reader tries it.
      onRefused('پوشه را نمی‌توان داخل خودش یا داخل یکی از زیرپوشه‌هایش منتقل کرد.');
      return;
    }
    onMove(source, folder);
  };

  return (
    <ul className="nvex-tree" role="tree" aria-label="فایل‌های پروژه" ref={listRef} onKeyDown={onKeyDown}>
      {rows.map((row, index) => {
        const { node } = row;
        const kind = fileKind(node.path, node.kind);
        const isFolder = node.kind === 'directory';
        const dropAllowed = isFolder && dragSource !== null && canDropInto(dragSource, node.path);
        return (
          <li role="none" key={node.path}>
            <div
              role="treeitem"
              aria-level={row.depth + 1}
              aria-setsize={row.setSize}
              aria-posinset={row.posInSet}
              aria-selected={selected === node.path}
              aria-expanded={isFolder ? row.expanded : undefined}
              tabIndex={index === activeIndex ? 0 : -1}
              data-path={node.path}
              data-drop={dropTarget === node.path ? 'true' : undefined}
              className="nvex-row"
              style={{ paddingInlineStart: 6 + row.depth * 14 }}
              onClick={() => onActivate(node.path)}
              onContextMenu={(event) => {
                event.preventDefault();
                onOpenMenu({ path: node.path, x: event.clientX, y: event.clientY, element: event.currentTarget });
              }}
              onPointerDown={(event) => startPress(event, node.path)}
              onPointerUp={endPress}
              onPointerCancel={endPress}
              onPointerMove={movePress}
              draggable={!node.readOnly}
              onDragStart={(event) => {
                // The transfer object is what a browser hands over; a synthetic
                // event in a test may not carry one, and a drag that cannot fill
                // it is still a drag this tree tracks in its own state.
                const transfer = event.dataTransfer;
                if (transfer !== undefined && transfer !== null) {
                  transfer.effectAllowed = 'move';
                  transfer.setData('text/plain', node.path);
                }
                setDragSource(node.path);
              }}
              onDragEnd={() => {
                setDragSource(null);
                setDropTarget(null);
              }}
              {...(isFolder
                ? {
                    onDragOver: (event: DragEvent<HTMLElement>) => {
                      if (!dropAllowed) return;
                      event.preventDefault();
                      event.dataTransfer.dropEffect = 'move';
                      setDropTarget(node.path);
                    },
                    onDragLeave: () => setDropTarget((current) => (current === node.path ? null : current)),
                    onDrop: (event: DragEvent<HTMLElement>) => handleDrop(event, node.path),
                  }
                : {})}
            >
              <span className="nvex-row__caret" data-direction={rtl ? 'rtl' : 'ltr'} aria-hidden="true">
                {isFolder ? '▸' : ''}
              </span>
              <span className="nvex-row__mark" data-kind={kind} aria-hidden="true">
                {isFolder ? '' : (MARK[kind] ?? '•')}
              </span>
              <span className="nvex-row__name">{node.name}</span>
              {node.readOnly && <span className="nvex-row__badge">فقط‌خواندنی</span>}
            </div>
          </li>
        );
      })}
    </ul>
  );
}
