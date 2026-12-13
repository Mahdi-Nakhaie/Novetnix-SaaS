import { useState } from 'react';
import Typography from '@mui/material/Typography';
import { ConfirmDialog, Glyph } from '../shared/components';
import { useDocuments } from '../workspace/documents';

/**
 * The document tabs.
 *
 * One strip for the whole workspace, not one per module: a notebook and a
 * Python file are open in the same place, and a reader switching between them
 * should not have to look in a different row depending on which kind of file it
 * is.
 *
 * Closing a tab that holds unsaved text asks first, and the question names the
 * file. That is the only reason this component holds state at all.
 */
export function WorkspaceTabs() {
  const documents = useDocuments();
  const { tabs, active, dirty } = documents.state;
  const [pendingClose, setPendingClose] = useState<string | null>(null);

  if (tabs.length === 0) return null;

  const requestClose = (path: string): void => {
    if (dirty.has(path)) {
      setPendingClose(path);
      return;
    }
    documents.close(path);
  };

  return (
    <div className="nvws-tabs">
      <div className="nvws-tabs__list" role="tablist" aria-label="فایل‌های باز">
        {tabs.map((tab) => {
          const isActive = tab.path === active;
          const isDirty = dirty.has(tab.path);
          const name = tab.path.slice(tab.path.lastIndexOf('/') + 1);
          return (
            <div key={tab.path} className="nvws-tab" data-active={isActive ? 'true' : 'false'} data-missing={tab.missing ? 'true' : 'false'}>
              <button
                type="button"
                role="tab"
                aria-selected={isActive}
                className="nvws-tab__label"
                title={tab.path}
                onClick={() => documents.activate(tab.path)}
              >
                {isDirty && <span className="nvws-tab__dot" aria-label="ذخیره‌نشده" />}
                <Typography component="span" variant="caption" className="nvws-tab__name">
                  {name}
                </Typography>
              </button>
              <button type="button" className="nvws-tab__close" aria-label={`بستن ${name}`} onClick={() => requestClose(tab.path)}>
                <Glyph name="close" size={12} />
              </button>
            </div>
          );
        })}
      </div>

      <ConfirmDialog
        open={pendingClose !== null}
        onClose={() => setPendingClose(null)}
        title="بستن تب"
        message={`«${pendingClose ?? ''}» تغییر ذخیره‌نشده دارد. با بستن، این تغییرها از دست می‌روند.`}
        confirmLabel="بستن بدون ذخیره"
        tone="danger"
        onConfirm={() => {
          if (pendingClose !== null) documents.close(pendingClose);
          setPendingClose(null);
        }}
      />
    </div>
  );
}
