import type { CellOutput as Output } from './api';

/**
 * One cell's answer, as the runner wrote it.
 *
 * Only what the backend actually sends is drawn: stdout, stderr, the value of
 * the last expression, the error text and the figures it produced. An empty
 * field prints nothing at all — a block labelled "stdout" with no text under it
 * is noise the reader has to read past.
 *
 * A long answer scrolls inside its own box. The notebook is a scroller itself,
 * and an output that stretched it would move the next cell off the screen.
 */
export function CellOutputView({ output }: { output: Output }) {
  const empty =
    output.stdout === '' && output.stderr === '' && output.error === '' && output.result === null && output.images.length === 0;

  return (
    <div className="nvnb-out" data-status={output.status}>
      {output.stdout !== '' && (
        <div className="nvnb-out__block">
          <span className="nvnb-out__label">stdout</span>
          <pre className="nvnb-out__text">{output.stdout}</pre>
        </div>
      )}
      {output.stderr !== '' && (
        <div className="nvnb-out__block">
          <span className="nvnb-out__label">stderr</span>
          <pre className="nvnb-out__text nvnb-out__text--err">{output.stderr}</pre>
        </div>
      )}
      {output.result !== null && output.result !== '' && (
        <div className="nvnb-out__block">
          <span className="nvnb-out__label">نتیجه</span>
          <pre className="nvnb-out__text nvnb-out__text--value">{output.result}</pre>
        </div>
      )}
      {output.error !== '' && (
        <div className="nvnb-out__block">
          <span className="nvnb-out__label">خطا</span>
          <pre className="nvnb-out__text nvnb-out__text--err">{output.error}</pre>
        </div>
      )}
      {output.images.length > 0 && (
        <div className="nvnb-out__figures">
          {output.images.map((image, index) => (
            <figure key={`${image.name}-${index}`} className="nvnb-out__figure">
              <img alt={`نمودار تولیدشده در این سلول (${image.name})`} src={`data:image/png;base64,${image.data}`} />
            </figure>
          ))}
        </div>
      )}
      {output.truncated && (
        <p className="nvnb-out__note">خروجی این سلول به سقف مجاز رسید و ادامهٔ آن نمایش داده نشده است.</p>
      )}
      {empty && <p className="nvnb-out__note">این اجرا خروجی متنی نداشت.</p>}
    </div>
  );
}
