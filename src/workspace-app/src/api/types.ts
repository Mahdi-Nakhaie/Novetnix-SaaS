/**
 * Response shapes the foundation actually reads.
 *
 * Only the fields this task consumes are typed. The backend answers with more
 * (and will keep changing), so each interface is deliberately open: an unknown
 * key is allowed and simply ignored, instead of the type pretending the payload
 * is a closed set the server must not extend.
 */

/** `GET /workspace/runtime` — the runner's own health answer, passed through. */
export interface RuntimeHealth {
  readonly status?: string;
  readonly python?: string;
  readonly packages?: Readonly<Record<string, string>>;
  readonly [key: string]: unknown;
}

/** `GET /workspace/versions` — the plan policy plus the version list. */
export interface VersionPolicy {
  readonly enabled?: boolean;
  readonly plan?: string;
  readonly limit?: number;
  readonly [key: string]: unknown;
}

export interface VersionSummary {
  readonly id?: number;
  readonly revision?: number;
  readonly source?: string;
  readonly created_at?: string;
  readonly [key: string]: unknown;
}

export interface VersionPanel {
  readonly policy?: VersionPolicy;
  readonly versions?: readonly VersionSummary[];
  readonly [key: string]: unknown;
}
