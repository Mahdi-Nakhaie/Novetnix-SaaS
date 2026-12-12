/**
 * The explorer feature's public surface.
 *
 * The shell imports the panel and nothing else; everything below it — the tree
 * model, the request shapes, the dialogs — stays an implementation detail of
 * this folder, so the next module can be added without reading through it.
 */
export { ExplorerPanel, type ExplorerPanelProps } from './ExplorerPanel';
