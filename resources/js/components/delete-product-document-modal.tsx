import { router } from '@inertiajs/react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { t, tn } from '@/lib/i18n';
import { destroy } from '@/routes/products/documents';
import { destroy as unlink } from '@/routes/products/documents/links';
import type { ProductDocument } from '@/types';

type Props = {
    organizationSlug: string;
    productId: number;
    document: ProductDocument | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

/**
 * Delete a document, or -- for one shared with other versions -- take it
 * off this version only.
 *
 * Deleting a shared document deletes it for every version holding it, so
 * the dialog names them, and offers the narrower move first.
 */
export default function DeleteProductDocumentModal({
    organizationSlug,
    productId,
    document,
    open,
    onOpenChange,
}: Props) {
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const sharedWith = document?.shared_with ?? [];
    const isShared = document?.is_shared ?? false;

    /**
     * A refusal comes back as an error on the document as a whole -- it is
     * shared with a version this person may not change, or this is the
     * last version holding it -- and is said here, where it was asked.
     */
    const visit = (route: ReturnType<typeof destroy>) => {
        router.visit(route, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setError(null);
                setProcessing(true);
            },
            onFinish: () => setProcessing(false),
            onError: (errors) =>
                setError(errors.document ?? Object.values(errors)[0] ?? null),
            onSuccess: () => onOpenChange(false),
        });
    };

    const changeOpen = (next: boolean) => {
        setError(null);
        onOpenChange(next);
    };

    const deleteDocument = () => {
        if (!document) {
            return;
        }

        visit(destroy([organizationSlug, productId, document.id]));
    };

    const removeFromThisVersion = () => {
        if (!document) {
            return;
        }

        visit(unlink([organizationSlug, productId, document.id]));
    };

    return (
        <Dialog open={open} onOpenChange={changeOpen}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{t('Delete document')}</DialogTitle>
                    <DialogDescription>
                        {tn(
                            'This action cannot be undone. This will permanently delete :name and the file behind it.',
                            {
                                name: (
                                    <strong>
                                        {document?.title ?? document?.name}
                                    </strong>
                                ),
                            },
                        )}
                    </DialogDescription>
                    {sharedWith.length > 0 ? (
                        <p
                            className="text-sm font-medium"
                            data-test="delete-document-shared-with"
                        >
                            {t(
                                'This document is shared with :versions. Deleting it removes it from those versions too.',
                                {
                                    versions: sharedWith
                                        .map((version) => version.label)
                                        .join(', '),
                                },
                            )}
                        </p>
                    ) : null}
                    <InputError message={error ?? undefined} />
                </DialogHeader>

                <DialogFooter className="gap-2">
                    <DialogClose asChild>
                        <Button variant="secondary">{t('Cancel')}</Button>
                    </DialogClose>

                    {isShared ? (
                        <Button
                            variant="outline"
                            data-test="unlink-document-confirm"
                            disabled={processing}
                            onClick={removeFromThisVersion}
                        >
                            {t('Remove from this version')}
                        </Button>
                    ) : null}

                    <Button
                        variant="destructive"
                        data-test="delete-document-confirm"
                        disabled={processing}
                        onClick={deleteDocument}
                    >
                        {isShared
                            ? t('Delete everywhere')
                            : t('Delete document')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
