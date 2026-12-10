import { Form, Head, Link, router, useForm } from '@inertiajs/react';
import {
    CheckCircle2,
    Circle,
    Download,
    FileText,
    Hourglass,
    Info,
    Trash2,
    XCircle,
} from 'lucide-react';
import { useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import { CountryCombobox } from '@/components/country-combobox';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import SaveButton from '@/components/save-button';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { t, tk } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import { edit, index } from '@/routes/organizations';
import {
    declaration as declarationPdf,
    show,
    submit,
    update,
} from '@/routes/organizations/application';
import {
    destroy as destroyDocument,
    show as showDocument,
    store as storeDocument,
} from '@/routes/organizations/application/documents';
import type { CountryOption } from '@/types/products';

type Status =
    | 'draft'
    | 'submitted'
    | 'documents_requested'
    | 'approved'
    | 'rejected';

type Details = {
    legal_name: string | null;
    legal_form: string | null;
    registration_number: string | null;
    vat_number: string | null;
    street: string | null;
    address_line_2: string | null;
    postal_code: string | null;
    city: string | null;
    country: string | null;
    represented_by: string | null;
    phone: string | null;
    email: string | null;
    website: string | null;
    business_description: string | null;
};

type ApplicationDocument = {
    id: number;
    type: string;
    typeLabel: string;
    name: string;
    size: number;
    uploadedAt: string | null;
};

type DocumentTypeOption = {
    value: string;
    label: string;
    description: string;
    required: boolean;
};

type Props = {
    organization: {
        id: number;
        name: string;
        slug: string;
        status: Status;
        statusLabel: string;
        statusDescription: string;
        submittedAt: string | null;
        rejectionReason: string | null;
    };
    details: Details;
    documents: ApplicationDocument[];
    openRequest: {
        message: string;
        requestedTypes: string[];
        requestedAt: string | null;
    } | null;
    missingDetails: string[];
    missingDocuments: string[];
    declaration: { version: string; html: string };
    signedDeclaration: {
        signerName: string;
        signerRole: string;
        acceptedAt: string;
        hasPdf: boolean;
    } | null;
    canEdit: boolean;
    availableCountries: CountryOption[];
    legalForms: { value: string; label: string }[];
    documentTypes: DocumentTypeOption[];
};

/**
 * A distributor's application to be let onto the platform.
 *
 * Three steps on one page -- company details, documents, the declaration --
 * because the applicant goes back and forth between them, and the last one
 * only makes sense once the other two are complete. Read-only once it has
 * been sent, so the applicant can still see what they declared.
 */
export default function OrganizationApplication({
    organization,
    details,
    documents,
    openRequest,
    missingDetails,
    missingDocuments,
    declaration,
    signedDeclaration,
    canEdit,
    availableCountries,
    legalForms,
    documentTypes,
}: Props) {
    const pageTitle = t('Application for :name', { name: organization.name });
    const detailsComplete = missingDetails.length === 0;
    const documentsComplete = missingDocuments.length === 0;

    return (
        <>
            <Head title={pageTitle} />

            <div className="flex flex-col space-y-10">
                <StatusHeader
                    organization={organization}
                    openRequest={openRequest}
                />

                <section className="space-y-6" data-test="application-details">
                    <StepHeading
                        number={1}
                        title={t('Company details')}
                        complete={detailsComplete}
                    />
                    {canEdit ? (
                        <DetailsForm
                            slug={organization.slug}
                            details={details}
                            missingDetails={missingDetails}
                            availableCountries={availableCountries}
                            legalForms={legalForms}
                        />
                    ) : (
                        <DetailsSummary
                            details={details}
                            availableCountries={availableCountries}
                            legalForms={legalForms}
                        />
                    )}
                </section>

                <section
                    className="space-y-6 border-t pt-8"
                    data-test="application-documents"
                >
                    <StepHeading
                        number={2}
                        title={t('Documents')}
                        complete={documentsComplete}
                    />
                    <DocumentsStep
                        slug={organization.slug}
                        documents={documents}
                        documentTypes={documentTypes}
                        missingDocuments={missingDocuments}
                        canEdit={canEdit}
                    />
                </section>

                <section
                    className="space-y-6 border-t pt-8"
                    data-test="application-declaration"
                >
                    <StepHeading
                        number={3}
                        title={t('Declaration')}
                        complete={!canEdit && signedDeclaration !== null}
                    />
                    <DeclarationStep
                        slug={organization.slug}
                        declaration={declaration}
                        signedDeclaration={canEdit ? null : signedDeclaration}
                        canEdit={canEdit}
                        ready={detailsComplete && documentsComplete}
                        defaultSigner={details.represented_by ?? ''}
                    />
                </section>
            </div>
        </>
    );
}

function StatusHeader({
    organization,
    openRequest,
}: Pick<Props, 'organization' | 'openRequest'>) {
    const icon = {
        draft: <Circle className="size-4" />,
        submitted: <Hourglass className="size-4" />,
        documents_requested: <Info className="size-4" />,
        approved: <CheckCircle2 className="size-4" />,
        rejected: <XCircle className="size-4" />,
    }[organization.status];

    return (
        <div className="space-y-4">
            <div className="flex flex-wrap items-center gap-3">
                <h1 className="page-title">{t('Apply as a distributor')}</h1>
                <Badge
                    variant={
                        organization.status === 'rejected'
                            ? 'destructive'
                            : organization.status === 'approved'
                              ? 'default'
                              : 'secondary'
                    }
                    data-test="application-status"
                >
                    {organization.statusLabel}
                </Badge>
            </div>

            <Alert
                variant={
                    organization.status === 'rejected'
                        ? 'destructive'
                        : 'default'
                }
            >
                {icon}
                <AlertDescription>
                    <p>{organization.statusDescription}</p>
                    {organization.status === 'rejected' &&
                    organization.rejectionReason ? (
                        <p className="mt-2 whitespace-pre-line">
                            {organization.rejectionReason}
                        </p>
                    ) : null}
                </AlertDescription>
            </Alert>

            {openRequest ? (
                <Alert data-test="application-open-request">
                    <Info className="size-4" />
                    <AlertTitle>{t('What we still need')}</AlertTitle>
                    <AlertDescription>
                        <p className="whitespace-pre-line">
                            {openRequest.message}
                        </p>
                        {openRequest.requestedTypes.length > 0 ? (
                            <ul className="mt-2 list-disc pl-5">
                                {openRequest.requestedTypes.map((type) => (
                                    <li key={type}>{type}</li>
                                ))}
                            </ul>
                        ) : null}
                    </AlertDescription>
                </Alert>
            ) : null}

            {organization.status === 'approved' ? (
                <Button asChild>
                    <Link
                        href={dashboard({
                            current_organization: organization.slug,
                        })}
                    >
                        {t('Go to the dashboard')}
                    </Link>
                </Button>
            ) : null}
        </div>
    );
}

function StepHeading({
    number,
    title,
    complete,
}: {
    number: number;
    title: string;
    complete: boolean;
}) {
    return (
        <div className="flex items-center gap-3">
            <span
                className={cn(
                    'flex size-7 shrink-0 items-center justify-center rounded-full border text-sm font-medium',
                    complete &&
                        'border-emerald-600 bg-emerald-600 text-white dark:border-emerald-500 dark:bg-emerald-500',
                )}
            >
                {complete ? <CheckCircle2 className="size-4" /> : number}
            </span>
            <Heading variant="small" title={title} />
        </div>
    );
}

function Field({
    id,
    label,
    error,
    missing,
    hint,
    className,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    missing?: boolean;
    hint?: string;
    className?: string;
    children: ReactNode;
}) {
    return (
        <div className={cn('grid gap-2', className)}>
            <Label htmlFor={id}>
                {label}
                {missing ? (
                    <span className="text-muted-foreground ml-1 font-normal">
                        ({t('required')})
                    </span>
                ) : null}
            </Label>
            {children}
            {hint ? (
                <p className="text-muted-foreground text-xs">{hint}</p>
            ) : null}
            <InputError message={error} />
        </div>
    );
}

function DetailsForm({
    slug,
    details,
    missingDetails,
    availableCountries,
    legalForms,
}: {
    slug: string;
    details: Details;
    missingDetails: string[];
    availableCountries: CountryOption[];
    legalForms: { value: string; label: string }[];
}) {
    const [country, setCountry] = useState<string | null>(details.country);
    const [legalForm, setLegalForm] = useState<string>(
        details.legal_form ?? '',
    );
    const missing = (field: string) => missingDetails.includes(field);

    return (
        <Form
            {...update.form(slug)}
            options={{ preserveScroll: true }}
            className="space-y-6"
            data-test="application-details-form"
        >
            {({ errors, processing, isDirty, recentlySuccessful }) => (
                <>
                    <p className="text-muted-foreground text-sm">
                        {t(
                            'Enter your company exactly as it is registered. You can save and come back later; everything is needed before you send the application.',
                        )}
                    </p>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            id="application-legal-name"
                            label={t('Legal name')}
                            error={errors.legal_name}
                            missing={missing('legal_name')}
                            hint={t('As in the commercial register.')}
                        >
                            <Input
                                id="application-legal-name"
                                name="legal_name"
                                defaultValue={details.legal_name ?? ''}
                                data-test="application-legal-name"
                            />
                        </Field>
                        <Field
                            id="application-legal-form"
                            label={t('Legal form')}
                            error={errors.legal_form}
                            missing={missing('legal_form')}
                        >
                            <Select
                                name="legal_form"
                                value={legalForm}
                                onValueChange={setLegalForm}
                            >
                                <SelectTrigger
                                    id="application-legal-form"
                                    data-test="application-legal-form"
                                >
                                    <SelectValue
                                        placeholder={t('Choose a legal form')}
                                    />
                                </SelectTrigger>
                                <SelectContent>
                                    {legalForms.map((option) => (
                                        <SelectItem
                                            key={option.value}
                                            value={option.value}
                                            data-test={`legal-form-${option.value}`}
                                        >
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </Field>
                        <Field
                            id="application-registration-number"
                            label={t('Company number (UID)')}
                            error={errors.registration_number}
                            missing={missing('registration_number')}
                            hint={t(
                                'For a Swiss company, the UID such as CHE-123.456.789.',
                            )}
                        >
                            <Input
                                id="application-registration-number"
                                name="registration_number"
                                defaultValue={details.registration_number ?? ''}
                                placeholder="CHE-123.456.789"
                                data-test="application-registration-number"
                            />
                        </Field>
                        <Field
                            id="application-vat-number"
                            label={t('VAT number')}
                            error={errors.vat_number}
                            hint={t('If your company is registered for VAT.')}
                        >
                            <Input
                                id="application-vat-number"
                                name="vat_number"
                                defaultValue={details.vat_number ?? ''}
                                placeholder="CHE-123.456.789 MWST"
                                data-test="application-vat-number"
                            />
                        </Field>
                    </div>

                    <div className="grid gap-4">
                        <Field
                            id="application-street"
                            label={t('Street and number')}
                            error={errors.street}
                            missing={missing('street')}
                        >
                            <Input
                                id="application-street"
                                name="street"
                                autoComplete="address-line1"
                                defaultValue={details.street ?? ''}
                                data-test="application-street"
                            />
                        </Field>
                        <Field
                            id="application-address-line-2"
                            label={t('Address line 2')}
                            error={errors.address_line_2}
                        >
                            <Input
                                id="application-address-line-2"
                                name="address_line_2"
                                autoComplete="address-line2"
                                defaultValue={details.address_line_2 ?? ''}
                            />
                        </Field>
                        <div className="grid gap-4 sm:grid-cols-[10rem_1fr]">
                            <Field
                                id="application-postal-code"
                                label={t('Postal code')}
                                error={errors.postal_code}
                                missing={missing('postal_code')}
                            >
                                <Input
                                    id="application-postal-code"
                                    name="postal_code"
                                    autoComplete="postal-code"
                                    defaultValue={details.postal_code ?? ''}
                                    data-test="application-postal-code"
                                />
                            </Field>
                            <Field
                                id="application-city"
                                label={t('City')}
                                error={errors.city}
                                missing={missing('city')}
                            >
                                <Input
                                    id="application-city"
                                    name="city"
                                    autoComplete="address-level2"
                                    defaultValue={details.city ?? ''}
                                    data-test="application-city"
                                />
                            </Field>
                        </div>
                        <Field
                            id="application-country"
                            label={t('Country')}
                            error={errors.country}
                            missing={missing('country')}
                            className="sm:max-w-sm"
                        >
                            <CountryCombobox
                                id="application-country"
                                name="country"
                                options={availableCountries}
                                value={country}
                                onChange={setCountry}
                                invalid={errors.country !== undefined}
                                data-test="application-country"
                            />
                        </Field>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            id="application-represented-by"
                            label={t('Authorised signatory')}
                            error={errors.represented_by}
                            missing={missing('represented_by')}
                            hint={t(
                                'The person entitled to sign for the company.',
                            )}
                        >
                            <Input
                                id="application-represented-by"
                                name="represented_by"
                                autoComplete="name"
                                defaultValue={details.represented_by ?? ''}
                                data-test="application-represented-by"
                            />
                        </Field>
                        <Field
                            id="application-email"
                            label={t('Email')}
                            error={errors.email}
                            missing={missing('email')}
                        >
                            <Input
                                id="application-email"
                                name="email"
                                type="email"
                                autoComplete="email"
                                defaultValue={details.email ?? ''}
                                data-test="application-email"
                            />
                        </Field>
                        <Field
                            id="application-phone"
                            label={t('Phone')}
                            error={errors.phone}
                            missing={missing('phone')}
                        >
                            <Input
                                id="application-phone"
                                name="phone"
                                type="tel"
                                autoComplete="tel"
                                defaultValue={details.phone ?? ''}
                                data-test="application-phone"
                            />
                        </Field>
                        <Field
                            id="application-website"
                            label={t('Website')}
                            error={errors.website}
                        >
                            <Input
                                id="application-website"
                                name="website"
                                autoComplete="url"
                                defaultValue={details.website ?? ''}
                            />
                        </Field>
                    </div>

                    <Field
                        id="application-business-description"
                        label={t('What your company sells')}
                        error={errors.business_description}
                        missing={missing('business_description')}
                        hint={t(
                            'The kinds of products you place on the Swiss market, and where they come from.',
                        )}
                    >
                        <Textarea
                            id="application-business-description"
                            name="business_description"
                            rows={4}
                            maxLength={2000}
                            defaultValue={details.business_description ?? ''}
                            data-test="application-business-description"
                        />
                    </Field>

                    <SaveButton
                        processing={processing}
                        isDirty={isDirty}
                        recentlySuccessful={recentlySuccessful}
                        label={t('Save details')}
                        data-test="application-details-save"
                    />
                </>
            )}
        </Form>
    );
}

function DetailsSummary({
    details,
    availableCountries,
    legalForms,
}: {
    details: Details;
    availableCountries: CountryOption[];
    legalForms: { value: string; label: string }[];
}) {
    const country = availableCountries.find(
        (option) => option.value === details.country,
    )?.label;
    const legalForm = legalForms.find(
        (option) => option.value === details.legal_form,
    )?.label;
    const rows: [string, string | null | undefined][] = [
        [t('Legal name'), details.legal_name],
        [t('Legal form'), legalForm],
        [t('Company number (UID)'), details.registration_number],
        [t('VAT number'), details.vat_number],
        [
            t('Address'),
            [
                details.street,
                details.address_line_2,
                [details.postal_code, details.city].filter(Boolean).join(' '),
                country,
            ]
                .filter(Boolean)
                .join(', '),
        ],
        [t('Authorised signatory'), details.represented_by],
        [t('Email'), details.email],
        [t('Phone'), details.phone],
        [t('Website'), details.website],
        [t('What your company sells'), details.business_description],
    ];

    return (
        <dl className="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-[12rem_1fr]">
            {rows.map(([label, value]) => (
                <div key={label} className="contents">
                    <dt className="text-muted-foreground">{label}</dt>
                    <dd className="whitespace-pre-line">{value || '—'}</dd>
                </div>
            ))}
        </dl>
    );
}

function DocumentsStep({
    slug,
    documents,
    documentTypes,
    missingDocuments,
    canEdit,
}: {
    slug: string;
    documents: ApplicationDocument[];
    documentTypes: DocumentTypeOption[];
    missingDocuments: string[];
    canEdit: boolean;
}) {
    const checklist = documentTypes.filter(
        (option) => option.required || missingDocuments.includes(option.value),
    );

    return (
        <div className="space-y-6">
            <ul className="space-y-2 text-sm" data-test="application-checklist">
                {checklist.map((option) => {
                    const done = !missingDocuments.includes(option.value);

                    return (
                        <li key={option.value} className="flex gap-2">
                            {done ? (
                                <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-emerald-600" />
                            ) : (
                                <Circle className="text-muted-foreground mt-0.5 size-4 shrink-0" />
                            )}
                            <span>
                                <span className="font-medium">
                                    {option.label}
                                </span>
                                <span className="text-muted-foreground">
                                    {' — '}
                                    {option.description}
                                </span>
                            </span>
                        </li>
                    );
                })}
            </ul>

            {documents.length > 0 ? (
                <ul className="divide-y rounded-xl border">
                    {documents.map((document) => (
                        <li
                            key={document.id}
                            className="flex items-center gap-3 px-4 py-3 text-sm"
                            data-test="application-document"
                        >
                            <FileText className="text-muted-foreground size-4 shrink-0" />
                            <div className="min-w-0 flex-1">
                                <p className="truncate font-medium">
                                    {document.name}
                                </p>
                                <p className="text-muted-foreground text-xs">
                                    {document.typeLabel}
                                </p>
                            </div>
                            <Button variant="ghost" size="icon" asChild>
                                <a
                                    href={showDocument.url([slug, document.id])}
                                    aria-label={t('Download')}
                                >
                                    <Download className="size-4" />
                                </a>
                            </Button>
                            {canEdit ? (
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    aria-label={t('Remove')}
                                    data-test="application-document-remove"
                                    onClick={() =>
                                        router.delete(
                                            destroyDocument.url([
                                                slug,
                                                document.id,
                                            ]),
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            ) : null}
                        </li>
                    ))}
                </ul>
            ) : null}

            {canEdit ? (
                <UploadDocumentForm
                    slug={slug}
                    documentTypes={documentTypes}
                    initialType={
                        missingDocuments[0] ?? documentTypes[0]?.value ?? ''
                    }
                />
            ) : null}
        </div>
    );
}

/**
 * One paper at a time: a kind and a file.
 *
 * Posted as form data by hand, the way the other uploads in the app are, so
 * the file goes up as a file.
 */
function UploadDocumentForm({
    slug,
    documentTypes,
    initialType,
}: {
    slug: string;
    documentTypes: DocumentTypeOption[];
    initialType: string;
}) {
    const fileInput = useRef<HTMLInputElement>(null);
    const form = useForm<{ type: string; file: File | null }>({
        type: initialType,
        file: null,
    });

    const upload = (event: FormEvent) => {
        event.preventDefault();

        form.post(storeDocument.url(slug), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset('file');

                if (fileInput.current) {
                    fileInput.current.value = '';
                }
            },
        });
    };

    return (
        <form
            onSubmit={upload}
            className="bg-muted/40 grid gap-4 rounded-xl border p-4 sm:grid-cols-[16rem_1fr_auto] sm:items-end"
            data-test="application-upload-form"
        >
            <Field
                id="application-document-type"
                label={t('Kind of document')}
                error={form.errors.type}
            >
                <Select
                    value={form.data.type}
                    onValueChange={(value) => form.setData('type', value)}
                >
                    <SelectTrigger
                        id="application-document-type"
                        data-test="application-document-type"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {documentTypes.map((option) => (
                            <SelectItem
                                key={option.value}
                                value={option.value}
                                data-test={`document-type-${option.value}`}
                            >
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </Field>
            <Field
                id="application-document-file"
                label={t('File')}
                error={form.errors.file}
                hint={t('PDF, JPG, PNG or WebP, up to 10 MB.')}
            >
                <Input
                    ref={fileInput}
                    id="application-document-file"
                    type="file"
                    accept=".pdf,.jpg,.jpeg,.png,.webp"
                    onChange={(event) =>
                        form.setData('file', event.target.files?.[0] ?? null)
                    }
                    data-test="application-document-file"
                />
            </Field>
            <Button
                type="submit"
                disabled={form.processing || form.data.file === null}
                data-test="application-document-upload"
            >
                {t('Upload')}
            </Button>
        </form>
    );
}

function DeclarationStep({
    slug,
    declaration,
    signedDeclaration,
    canEdit,
    ready,
    defaultSigner,
}: {
    slug: string;
    declaration: Props['declaration'];
    signedDeclaration: Props['signedDeclaration'];
    canEdit: boolean;
    ready: boolean;
    defaultSigner: string;
}) {
    return (
        <div className="space-y-6">
            {signedDeclaration ? (
                <div
                    className="flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4 text-sm"
                    data-test="application-signed-declaration"
                >
                    <p>
                        {t('Signed by :name (:role) on :date.', {
                            name: signedDeclaration.signerName,
                            role: signedDeclaration.signerRole,
                            date: new Date(
                                signedDeclaration.acceptedAt,
                            ).toLocaleString(),
                        })}
                    </p>
                    {signedDeclaration.hasPdf ? (
                        <Button variant="secondary" asChild>
                            <a href={declarationPdf.url(slug)}>
                                <Download className="size-4" />
                                {t('Download PDF')}
                            </a>
                        </Button>
                    ) : null}
                </div>
            ) : null}

            {canEdit ? (
                <>
                    {/* Our own wording, rendered from Markdown on the server with raw HTML stripped. */}
                    <div
                        className="bg-muted/30 max-h-96 space-y-3 overflow-y-auto rounded-xl border p-5 text-sm leading-relaxed [&_li]:mb-2 [&_ol]:list-decimal [&_ol]:pl-5"
                        data-test="application-declaration-text"
                        dangerouslySetInnerHTML={{ __html: declaration.html }}
                    />

                    <Form
                        {...submit.form(slug)}
                        options={{ preserveScroll: true }}
                        className="space-y-6"
                        data-test="application-submit-form"
                    >
                        {({ errors, processing }) => (
                            <>
                                {errors.application || errors.documents ? (
                                    <Alert variant="destructive">
                                        <XCircle className="size-4" />
                                        <AlertDescription>
                                            <InputError
                                                message={errors.application}
                                            />
                                            <InputError
                                                message={errors.documents}
                                            />
                                        </AlertDescription>
                                    </Alert>
                                ) : null}

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Field
                                        id="application-signer-name"
                                        label={t('Your full name')}
                                        error={errors.signer_name}
                                    >
                                        <Input
                                            id="application-signer-name"
                                            name="signer_name"
                                            autoComplete="name"
                                            defaultValue={defaultSigner}
                                            required
                                            data-test="application-signer-name"
                                        />
                                    </Field>
                                    <Field
                                        id="application-signer-role"
                                        label={t('Your role in the company')}
                                        error={errors.signer_role}
                                    >
                                        <Input
                                            id="application-signer-role"
                                            name="signer_role"
                                            autoComplete="organization-title"
                                            placeholder={t(
                                                'e.g. Managing director',
                                            )}
                                            required
                                            data-test="application-signer-role"
                                        />
                                    </Field>
                                </div>

                                <div className="grid gap-2">
                                    <div className="flex items-start gap-3">
                                        <Checkbox
                                            id="application-declaration-accepted"
                                            name="declaration_accepted"
                                            className="mt-0.5"
                                            data-test="application-declaration-accepted"
                                        />
                                        <Label
                                            htmlFor="application-declaration-accepted"
                                            className="leading-snug font-normal"
                                        >
                                            {t(
                                                'I have read the declaration above. I confirm that everything stated in this application is true and that the company is responsible for what it has declared.',
                                            )}
                                        </Label>
                                    </div>
                                    <InputError
                                        message={errors.declaration_accepted}
                                    />
                                </div>

                                {!ready ? (
                                    <p className="text-muted-foreground text-sm">
                                        {t(
                                            'Complete the company details and upload the required documents before you send the application.',
                                        )}
                                    </p>
                                ) : null}

                                <Button
                                    type="submit"
                                    disabled={processing || !ready}
                                    data-test="application-submit"
                                >
                                    {t('Sign and send application')}
                                </Button>
                            </>
                        )}
                    </Form>
                </>
            ) : null}
        </div>
    );
}

OrganizationApplication.layout = (props: Props) => ({
    breadcrumbs: [
        {
            title: tk('Organizations'),
            href: index(),
        },
        {
            title: props.organization.name,
            href: edit(props.organization.slug),
        },
        {
            title: tk('Application'),
            href: show(props.organization.slug),
        },
    ],
});
