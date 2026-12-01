import type {
    PDFDocumentLoadingTask,
    PDFDocumentProxy,
    PDFPageProxy,
} from 'pdfjs-dist/legacy/build/pdf.mjs';
import { useEffect, useRef, useState } from 'react';
import type { RefObject } from 'react';
import type { PublicTranslate } from '@/lib/public-i18n';

type Props = {
    url: string;
    label: string;
    t: PublicTranslate;
};

/**
 * The finest a page is drawn at, however sharp the screen: a phone keeps
 * every drawn page in memory, and Safari gives up on a page's canvases
 * long before a desktop would.
 */
const MAX_PIXEL_RATIO = 2;

/**
 * Load pdf.js only once somebody opens a PDF. The legacy build, because
 * the phones a packet's QR code is scanned with are not all new.
 */
async function loadPdfJs() {
    const [pdfjs, worker] = await Promise.all([
        import('pdfjs-dist/legacy/build/pdf.mjs'),
        import('pdfjs-dist/legacy/build/pdf.worker.min.mjs?worker&url'),
    ]);

    pdfjs.GlobalWorkerOptions.workerSrc = worker.default;

    return pdfjs;
}

/**
 * A released PDF drawn page by page inside the public page.
 *
 * A browser's own viewer cannot be relied on here: a phone draws a PDF
 * inside a page as a still picture of its first page, and a desktop's
 * viewer offers to save and print it. Drawn by pdf.js, every page scrolls
 * the same everywhere, and nothing but the watermarked pages is shown.
 */
export default function PublicPdfViewer({ url, label, t }: Props) {
    const scroller = useRef<HTMLDivElement>(null);
    const [pdf, setPdf] = useState<PDFDocumentProxy | null>(null);
    const [failed, setFailed] = useState(false);
    const [width, setWidth] = useState(0);

    useEffect(() => {
        let cancelled = false;
        let task: PDFDocumentLoadingTask | null = null;

        Promise.all([
            loadPdfJs(),
            /*
             * Fetched whole in one request rather than by pdf.js in pieces:
             * the page is rate limited, and a reader should not be cut off
             * halfway through a report by their own viewer.
             */
            fetch(url).then((response) => {
                if (!response.ok) {
                    throw new Error(
                        `The document answered ${response.status}.`,
                    );
                }

                return response.arrayBuffer();
            }),
        ])
            .then(([pdfjs, bytes]) => {
                if (cancelled) {
                    return null;
                }

                task = pdfjs.getDocument({ data: new Uint8Array(bytes) });

                return task.promise;
            })
            .then((loaded) => {
                if (!cancelled && loaded !== null) {
                    setPdf(loaded);
                }
            })
            .catch(() => {
                if (!cancelled) {
                    setFailed(true);
                }
            });

        return () => {
            cancelled = true;
            void task?.destroy();
        };
    }, [url]);

    useEffect(() => {
        const element = scroller.current;

        if (element === null) {
            return;
        }

        const observer = new ResizeObserver(([entry]) =>
            setWidth(Math.floor(entry.contentRect.width)),
        );

        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    return (
        <div
            ref={scroller}
            className="size-full overflow-y-auto overscroll-contain p-3"
            aria-label={label}
            data-test="public-preview-pdf"
        >
            {failed ? (
                <div className="flex h-full flex-col items-center justify-center gap-3 p-6 text-center">
                    <p className="text-sm text-gray-500">{t('pdfNotShown')}</p>
                    <a
                        href={url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="rounded-lg border border-sky-200 bg-white px-3 py-1.5 text-xs font-medium text-sky-700 shadow-sm hover:bg-sky-50"
                    >
                        {t('openInNewTab')}
                    </a>
                </div>
            ) : pdf === null ? (
                <div
                    className="mx-auto flex aspect-[1/1.414] w-full animate-pulse items-center justify-center rounded-sm bg-white shadow-sm"
                    data-test="public-preview-pdf-loading"
                >
                    <p className="text-xs text-gray-400">{t('pdfLoading')}</p>
                </div>
            ) : (
                <div className="space-y-3">
                    {Array.from({ length: pdf.numPages }, (_, index) => (
                        <PdfPage
                            key={index + 1}
                            pdf={pdf}
                            pageNumber={index + 1}
                            width={width}
                            scroller={scroller}
                            label={t('pdfPage', {
                                page: String(index + 1),
                                pages: String(pdf.numPages),
                            })}
                        />
                    ))}
                </div>
            )}
        </div>
    );
}

/**
 * One page, drawn only while it is on screen or about to be, and let go
 * of again once it is scrolled well away. A report runs to a hundred
 * pages, and a phone cannot hold a hundred drawn pages at once.
 */
function PdfPage({
    pdf,
    pageNumber,
    width,
    scroller,
    label,
}: {
    pdf: PDFDocumentProxy;
    pageNumber: number;
    width: number;
    scroller: RefObject<HTMLDivElement | null>;
    label: string;
}) {
    const canvas = useRef<HTMLCanvasElement>(null);
    const [page, setPage] = useState<PDFPageProxy | null>(null);
    const [isNearView, setIsNearView] = useState(false);
    const [isDrawn, setIsDrawn] = useState(false);

    useEffect(() => {
        let cancelled = false;

        pdf.getPage(pageNumber).then(
            (loaded) => {
                if (!cancelled) {
                    setPage(loaded);
                }
            },
            () => undefined,
        );

        return () => {
            cancelled = true;
        };
    }, [pdf, pageNumber]);

    useEffect(() => {
        const element = canvas.current;

        if (element === null) {
            return;
        }

        const observer = new IntersectionObserver(
            (entries) =>
                setIsNearView(entries[entries.length - 1].isIntersecting),
            { root: scroller.current, rootMargin: '600px 0px' },
        );

        observer.observe(element);

        return () => observer.disconnect();
    }, [scroller]);

    useEffect(() => {
        const element = canvas.current;

        if (page === null || element === null || !isNearView || width === 0) {
            return;
        }

        const viewport = page.getViewport({
            scale: width / page.getViewport({ scale: 1 }).width,
        });
        const ratio = Math.min(window.devicePixelRatio || 1, MAX_PIXEL_RATIO);

        element.width = Math.floor(viewport.width * ratio);
        element.height = Math.floor(viewport.height * ratio);

        const task = page.render({
            canvas: element,
            viewport,
            transform: ratio === 1 ? undefined : [ratio, 0, 0, ratio, 0, 0],
        });

        task.promise.then(
            () => setIsDrawn(true),
            () => undefined,
        );

        return () => {
            task.cancel();
            setIsDrawn(false);
            element.width = 0;
            element.height = 0;
        };
    }, [page, isNearView, width]);

    const unscaled = page?.getViewport({ scale: 1 });

    return (
        <canvas
            ref={canvas}
            role="img"
            aria-label={label}
            data-test="public-preview-pdf-page"
            data-drawn={isDrawn ? 'true' : undefined}
            className="block h-auto w-full rounded-sm bg-white shadow-sm"
            style={{
                aspectRatio: unscaled
                    ? `${unscaled.width} / ${unscaled.height}`
                    : '1 / 1.414',
            }}
        />
    );
}
