import { useMemo, useState } from 'react';
import IconButton from '@mui/material/IconButton';
import Typography from '@mui/material/Typography';
import { EmptyState, Glyph, StatePanel } from '../shared/components';
import { useProjectSnapshot } from '../explorer/queries';
import { describeError } from '../shared/describe-error';
import './charts.css';

/**
 * Charts and visual output.
 *
 * The project's own files are the catalogue: a chart is a file under
 * `outputs/charts/`, and a picture the run produced is a PNG anywhere the run
 * wrote one. That is the same rule the legacy gallery uses, and it means this
 * panel invents nothing — what is listed is what the project really holds.
 *
 * An SVG is shown through an `<img>` with a `data:` URL, never inlined. An
 * inline SVG is markup that runs in the page's origin; through an image it is
 * a picture, and a script inside it cannot reach this document. That is the one
 * rule this file exists to keep.
 */

const CHART_DIR = 'outputs/charts/';
const IMAGE_EXTENSIONS = new Set(['png', 'svg', 'jpg', 'jpeg', 'webp']);
const MIME: Readonly<Record<string, string>> = {
  png: 'image/png',
  svg: 'image/svg+xml',
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  webp: 'image/webp',
};

export interface ChartEntry {
  readonly path: string;
  readonly format: string;
  readonly data: string;
}

function extensionOf(path: string): string {
  const name = path.slice(path.lastIndexOf('/') + 1);
  const dot = name.lastIndexOf('.');
  return dot <= 0 ? '' : name.slice(dot + 1).toLowerCase();
}

/**
 * The charts a project holds.
 *
 * A chart is a file under the chart folder; a picture the run wrote is a PNG
 * outside `inputs/` and `outputs/images/`, which are the project's own image
 * assets rather than a run's output. Both rules come from the legacy gallery,
 * so the two surfaces list the same files.
 */
export function chartEntries(files: Readonly<Record<string, { readonly kind: string; readonly data: string }>>): readonly ChartEntry[] {
  const entries: ChartEntry[] = [];
  for (const [path, entry] of Object.entries(files)) {
    if (entry.kind !== 'file') continue;
    const format = extensionOf(path);
    if (!IMAGE_EXTENSIONS.has(format)) continue;
    const inChartFolder = path.startsWith(CHART_DIR);
    const runPicture = format === 'png' && !path.startsWith('inputs/') && !path.startsWith('outputs/images/');
    if (!inChartFolder && !runPicture) continue;
    entries.push({ path, format, data: entry.data });
  }
  return entries.sort((a, b) => (a.path < b.path ? -1 : a.path > b.path ? 1 : 0));
}

export function ChartsPane({ projectId }: { projectId: number | null }) {
  const snapshot = useProjectSnapshot(projectId);
  const [zoom, setZoom] = useState<ChartEntry | null>(null);
  const [failed, setFailed] = useState<ReadonlySet<string>>(() => new Set());

  const charts = useMemo(() => (snapshot.data === undefined ? [] : chartEntries(snapshot.data.files)), [snapshot.data]);

  if (projectId === null) {
    return <StatePanel icon="eye" title="پروژه‌ای انتخاب نشده" description="نمودارها از فایل‌های پروژه خوانده می‌شوند." compact />;
  }
  if (snapshot.isPending) return <StatePanel icon="eye" title="در حال خواندن نمودارها…" compact />;
  if (snapshot.isError) {
    return <StatePanel tone="error" icon="alert" title="نمودارها خوانده نشد" description={describeError(snapshot.error)} compact />;
  }

  if (charts.length === 0) {
    return (
      <EmptyState
        icon="eye"
        title="هنوز نموداری در این پروژه نیست"
        description={'نموداری که با plt.savefig("outputs/charts/chart.png") ذخیره شود، یا تصویری که اجرا تولید کند، اینجا نمایش داده می‌شود.'}
        compact
      />
    );
  }

  return (
    <div className="nvch">
      <div className="nvch__head">
        <Typography component="span" variant="caption" color="text.secondary">
          {charts.length.toLocaleString('fa-IR')} نمودار
        </Typography>
      </div>
      <div className="nvch__grid">
        {charts.map((chart) => {
          const broken = failed.has(chart.path);
          return (
            <figure key={chart.path} className="nvch__card" data-broken={broken ? 'true' : 'false'}>
              {broken ? (
                <div className="nvch__broken">
                  <Glyph name="alert" size={20} />
                  <span>این فایل به‌عنوان تصویر خوانده نشد.</span>
                </div>
              ) : (
                <button
                  type="button"
                  className="nvch__open"
                  aria-label={`بزرگ‌نمایی ${chart.path}`}
                  onClick={() => setZoom(chart)}
                >
                  {/* The picture goes through an image element, so nothing inside
                      it can run in this page. */}
                  <img
                    src={`data:${MIME[chart.format] ?? 'application/octet-stream'};base64,${chart.data}`}
                    alt={`نمودار ${chart.path}`}
                    loading="lazy"
                    onError={() =>
                      setFailed((current) => {
                        const next = new Set(current);
                        next.add(chart.path);
                        return next;
                      })
                    }
                  />
                </button>
              )}
              <figcaption className="nvch__caption">
                <span className="nvch__name" dir="ltr" title={chart.path}>
                  {chart.path}
                </span>
                <a className="nvch__download" href={`data:${MIME[chart.format] ?? 'application/octet-stream'};base64,${chart.data}`} download={chart.path.slice(chart.path.lastIndexOf('/') + 1)}>
                  دانلود
                </a>
              </figcaption>
            </figure>
          );
        })}
      </div>

      {zoom !== null && (
        <div
          className="nvch__zoom"
          role="dialog"
          aria-modal="true"
          aria-label={`نمایش بزرگ ${zoom.path}`}
          onClick={() => setZoom(null)}
          onKeyDown={(event) => {
            if (event.key === 'Escape') setZoom(null);
          }}
        >
          <div className="nvch__zoom-inner">
            <img src={`data:${MIME[zoom.format] ?? 'application/octet-stream'};base64,${zoom.data}`} alt={`نمودار ${zoom.path}`} />
            <div className="nvch__zoom-bar">
              <span dir="ltr">{zoom.path}</span>
              <IconButton size="small" aria-label="بستن نمایش بزرگ" onClick={() => setZoom(null)}>
                <Glyph name="close" size={16} />
              </IconButton>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
