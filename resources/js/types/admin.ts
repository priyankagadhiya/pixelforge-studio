export type ReportRow = {
    date: string | null;
    empty: boolean;
    generations: {
        queued: number;
        processing: number;
        succeeded: number;
        failed: number;
    };
    provider_cost: string;
    markup: string;
    revenue: string;
    margin: string;
    margin_negative: boolean;
    credit_granted: string;
    credit_purchased: string;
};

export type ReconciliationPair = {
    pixelforge: string;
    ours: string;
    difference: string;
};

export type ReconciliationRow = {
    date: string | null;
    empty: boolean;
    matches: boolean;
    differs: string[];
    cost: ReconciliationPair;
    generations: ReconciliationPair;
    tokens: ReconciliationPair;
};

export type Reconciliation =
    | {
          status: 'ok';
          days: ReconciliationRow[];
          total: ReconciliationRow;
          mismatched_days: number;
          matches: boolean;
      }
    | { status: 'unavailable'; reason: string; retry_at: string };

export type ProblemList<T> = { count: number; rows: T[] };

export type AdminProblems = {
    unbilled_losses: ProblemList<{
        id: number;
        user: string;
        provider_cost: string | null;
        failure_code: string | null;
        completed_at: string | null;
        events: string[];
    }> & { total_cost: string };
    pricing_failures: ProblemList<{
        id: number;
        user: string;
        status: string;
        error: string | null;
        failed_at: string | null;
    }>;
    stuck: ProblemList<{
        id: number;
        user: string;
        status: string;
        waiting_since: string | null;
        pixelforge_id: string | null;
    }>;
    unmatched_events: ProblemList<{
        id: number;
        event_id: string;
        type: string;
        pixelforge_id: string | null;
        received_at: string;
    }>;
};

export type ReportUser = {
    id: number;
    email: string;
    deleted: boolean;
    generations: ReportRow['generations'];
    provider_cost: string;
    revenue: string;
    margin: string;
    margin_negative: boolean;
    credit_granted: string;
    credit_purchased: string;
    balance: string;
    balance_negative: boolean;
    held: string;
};

export type ReportUsers = {
    count: number;
    limit: number;
    rows: ReportUser[];
};
