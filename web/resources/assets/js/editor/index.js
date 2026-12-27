/** The editor for another project (README.md). DemoBox loads the same files, in pieces. */
export { configureEditor } from './host.js';
export { DocumentEditor, DocumentView } from './DocumentEditor.jsx';
export { Presenter, SlidesEditor, SlidesView, printSlides } from './Slides.jsx';
export { downloadDocx, downloadPptx } from './export-files.js';
export { buildBrandKitSnapshot } from './visuals/visual-brand-kit.js';
