import { FileText, ImageIcon } from 'lucide-react';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import PublicPdfViewer from '@/components/public-pdf-viewer';
import type { PublicTranslate } from '@/lib/public-i18n';

/**
 * What the public page can show in its viewer: a picture of the article or
 * one of its released PDFs, both already watermarked by the server.
 */
export type PublicPreview = {
    kind: 'image' | 'pdf';
    name: string;
    url: string;
};

type Props = {
    preview: PublicPreview | null;
    onClose: () => void;
    t: PublicTranslate;
};

/**
 * Show a picture or a PDF from the public page without leaving it.
 *
 * A reader holding the packet wants a glance at the certificate or a closer
 * look at the article, not a file in the downloads folder, so the viewer is
 * all there is: the page offers nothing to download. A PDF is drawn page by
 * page by the page itself, so it scrolls on a phone as it does on a desktop.
 */
export default function PublicPreviewDialog({ preview, onClose, t }: Props) {
    return (
        <Dialog
            open={preview !== null}
            onOpenChange={(open) => (open ? undefined : onClose())}
        >
            {preview !== null ? (
                <DialogContent
                    className="flex max-h-[92dvh] flex-col gap-0 overflow-hidden border-0 bg-white p-0 text-gray-900 sm:max-w-3xl"
                    data-test="public-preview-dialog"
                >
                    <div className="flex items-center gap-3 border-b border-gray-100 p-4 pr-12">
                        <div className="flex size-9 shrink-0 items-center justify-center rounded-xl border border-sky-100 bg-sky-50">
                            {preview.kind === 'pdf' ? (
                                <FileText className="size-[18px] text-sky-700" />
                            ) : (
                                <ImageIcon className="size-[18px] text-sky-700" />
                            )}
                        </div>
                        <DialogTitle className="min-w-0 flex-1 truncate text-sm font-semibold">
                            {preview.name}
                        </DialogTitle>
                        <DialogDescription className="sr-only">
                            {t('previewOf', { name: preview.name })}
                        </DialogDescription>
                    </div>

                    {/*
                     * A fixed share of the window rather than the file's own
                     * shape: a tall certificate and a wide photo both have to
                     * fit without pushing the buttons off a phone's screen.
                     */}
                    <div className="flex h-[70dvh] items-center justify-center bg-gray-100">
                        {preview.kind === 'image' ? (
                            <img
                                src={preview.url}
                                alt={preview.name}
                                data-test="public-preview-image"
                                className="max-h-full max-w-full object-contain p-4"
                            />
                        ) : (
                            <PublicPdfViewer
                                key={preview.url}
                                url={preview.url}
                                label={t('previewOf', { name: preview.name })}
                                t={t}
                            />
                        )}
                    </div>

                    <div className="flex justify-end gap-2 border-t border-gray-100 p-3">
                        <button
                            type="button"
                            onClick={onClose}
                            className="rounded-lg px-3 py-1.5 text-xs font-medium text-gray-600 hover:bg-gray-100"
                        >
                            {t('close')}
                        </button>
                    </div>
                </DialogContent>
            ) : null}
        </Dialog>
    );
}
