export type GenerationStatus = 'queued' | 'processing' | 'succeeded' | 'failed';

export type Generation = {
    id: number;
    status: GenerationStatus;
    prompt: string;
    size: string;
    quality: string;
    image_url: string | null;
    charge: string | null;
    failure_code: string | null;
    failure_message: string | null;
};

export type GenerateOptions = {
    sizes: string[];
    qualities: string[];
    default_size: string;
    default_quality: string;
    prompt_max_length: number;
    reference_images_max: number;
    reference_image_max_length: number;
};

export type HistoryGeneration = Generation & {
    created_at: string | null;
    charge_label: string;
};

export type HistoryFilter = 'all' | 'succeeded' | 'failed' | 'in_progress';

export type PaginationLink = {
    url: string | null;
    label: string;
    active: boolean;
};

export type HistoryPage = {
    data: HistoryGeneration[];
    links: { prev: string | null; next: string | null };
    meta: {
        current_page: number;
        last_page: number;
        from: number | null;
        to: number | null;
        total: number;
        links: PaginationLink[];
    };
};
