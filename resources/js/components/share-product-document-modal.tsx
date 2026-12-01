import { Form } from '@inertiajs/react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { t } from '@/lib/i18n';
import { store } from '@/routes/products/documents/links';
import type { ProductDocument, ProductVersion } from '@/types';

type Props = {
    organizationSlug: string;
    productId: number;
    document: ProductDocument | null;
    /** The product's other versions, whether or not they hold it already. */
    otherVersions: ProductVersion[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
};

/**
 * File one of the product's papers against other versions of it too.
 *
 * The file is shared rather than copied, so a declaration that covers both
 * versions is renewed once. The versions already holding it are shown
 * ticked and cannot be unticked here: taking it off one is done from that
 * version's own page.
 */
export default function ShareProductDocumentModal({
    organizationSlug,
    productId,
    document,
    otherVersions,
    open,
    onOpenChange,
}: Props) {
    if (document === null) {
        return null;
    }

    const sharedIds = document.shared_with.map((version) => version.id);

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent>
                <Form
                    key={`${document.id}-${String(open)}`}
                    {...store.form([organizationSlug, productId, document.id])}
                    options={{ preserveScroll: true }}
                    className="space-y-6"
                    onSuccess={() => onOpenChange(false)}
                >
                    {({ errors, processing }) => (
                        <>
                            <DialogHeader>
                                <DialogTitle>
                                    {t('Share with other versions')}
                                </DialogTitle>
                                <DialogDescription>
                                    {t(
                                        'The same file is added to the versions you pick. Renaming or deleting it later changes it for all of them.',
                                    )}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="grid gap-2">
                                {otherVersions.map((version) => {
                                    const shared = sharedIds.includes(
                                        version.id,
                                    );

                                    return (
                                        <label
                                            key={version.id}
                                            className="flex items-center gap-2 text-sm"
                                        >
                                            <Checkbox
                                                name={
                                                    shared
                                                        ? undefined
                                                        : 'product_ids[]'
                                                }
                                                value={String(version.id)}
                                                data-test={`share-document-version-${version.id}`}
                                                defaultChecked={shared}
                                                disabled={shared}
                                            />
                                            {version.label}
                                            {shared ? (
                                                <span className="text-muted-foreground text-xs">
                                                    {t('already has it')}
                                                </span>
                                            ) : null}
                                        </label>
                                    );
                                })}
                                <InputError
                                    message={
                                        errors.product_ids ??
                                        Object.entries(errors).find(([key]) =>
                                            key.startsWith('product_ids.'),
                                        )?.[1]
                                    }
                                />
                            </div>

                            <DialogFooter className="gap-2">
                                <DialogClose asChild>
                                    <Button variant="secondary">
                                        {t('Cancel')}
                                    </Button>
                                </DialogClose>

                                <Button
                                    type="submit"
                                    data-test="share-document-confirm"
                                    disabled={processing}
                                >
                                    {t('Share')}
                                </Button>
                            </DialogFooter>
                        </>
                    )}
                </Form>
            </DialogContent>
        </Dialog>
    );
}
