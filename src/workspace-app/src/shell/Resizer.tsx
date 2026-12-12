import { useEffect, useRef, type KeyboardEvent, type PointerEvent } from 'react';

/**
 * A drag handle that is also a keyboard control.
 *
 * A separator that only responds to a pointer excludes anyone using a keyboard,
 * so the same element is focusable, reports its range, and moves in 16px steps
 * with the arrow keys. Pointer capture keeps the drag working when the pointer
 * leaves the five-pixel strip, which it always does.
 */
export interface ResizerProps {
  readonly orientation: 'vertical' | 'horizontal';
  readonly label: string;
  /** Current size, for the keyboard step and the ARIA value. */
  readonly value: number;
  readonly min: number;
  readonly max: number;
  /** Called with the new size while dragging and after a key press. */
  readonly onResize: (size: number) => void;
  readonly className?: string;
}

const STEP = 16;

export function Resizer({ orientation, label, value, min, max, onResize, className }: ResizerProps) {
  const dragging = useRef<{ start: number; from: number } | null>(null);
  const vertical = orientation === 'vertical';

  // The pointer handlers are attached to the window while dragging so the drag
  // survives the pointer leaving the handle.
  useEffect(() => {
    const move = (event: globalThis.PointerEvent): void => {
      const drag = dragging.current;
      if (drag === null) return;
      const delta = vertical ? drag.start - event.clientX : drag.start - event.clientY;
      // RTL: the sidebar grows away from the inline start edge, so a drag to the
      // left increases its width.
      onResize(Math.min(max, Math.max(min, drag.from + delta)));
    };
    const up = (): void => {
      dragging.current = null;
      document.body.style.removeProperty('cursor');
      document.body.style.removeProperty('user-select');
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', up);
    window.addEventListener('pointercancel', up);
    return () => {
      window.removeEventListener('pointermove', move);
      window.removeEventListener('pointerup', up);
      window.removeEventListener('pointercancel', up);
    };
  }, [max, min, onResize, vertical]);

  const start = (event: PointerEvent<HTMLDivElement>): void => {
    event.preventDefault();
    dragging.current = { start: vertical ? event.clientX : event.clientY, from: value };
    document.body.style.cursor = vertical ? 'col-resize' : 'row-resize';
    document.body.style.userSelect = 'none';
  };

  const key = (event: KeyboardEvent<HTMLDivElement>): void => {
    const back = vertical ? 'ArrowLeft' : 'ArrowUp';
    const forward = vertical ? 'ArrowRight' : 'ArrowDown';
    if (event.key !== back && event.key !== forward) return;
    event.preventDefault();
    // In RTL the inline-start edge is the right one, so "grow" is the left arrow.
    const direction = event.key === back ? 1 : -1;
    onResize(Math.min(max, Math.max(min, value + direction * STEP * (vertical ? 1 : -1))));
  };

  return (
    <div
      role="separator"
      aria-orientation={orientation}
      aria-label={label}
      aria-valuenow={Math.round(value)}
      aria-valuemin={min}
      aria-valuemax={max}
      tabIndex={0}
      className={className === undefined ? 'nvws-resizer' : `nvws-resizer ${className}`}
      onPointerDown={start}
      onKeyDown={key}
    />
  );
}
