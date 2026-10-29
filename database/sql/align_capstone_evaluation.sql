INSERT INTO public.roles (name)
VALUES ('admin'), ('auditor'), ('contractor')
ON CONFLICT (name) DO NOTHING;

ALTER TABLE public.evaluations
    ADD COLUMN IF NOT EXISTS assignment_id integer,
    ADD COLUMN IF NOT EXISTS raw_response jsonb,
    ADD COLUMN IF NOT EXISTS model_name varchar(255),
    ADD COLUMN IF NOT EXISTS model_version varchar(255),
    ADD COLUMN IF NOT EXISTS inference_duration_sec numeric(10, 3);

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conrelid = 'public.evaluations'::regclass
          AND conname IN ('evaluations_assignment_id_foreign', 'evaluations_assignment_id_fkey')
    ) THEN
        ALTER TABLE public.evaluations
            ADD CONSTRAINT evaluations_assignment_id_foreign
            FOREIGN KEY (assignment_id) REFERENCES public.auditor_assignments (assignment_id)
            ON DELETE RESTRICT;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'evaluation_details' AND column_name = 'detail_id'
    ) THEN
        ALTER TABLE public.evaluation_details RENAME COLUMN detail_id TO evaluation_detail_id;
    END IF;
END $$;

ALTER TABLE public.evaluation_details
    ADD COLUMN IF NOT EXISTS created_at timestamp with time zone,
    ADD COLUMN IF NOT EXISTS updated_at timestamp with time zone;

ALTER TABLE public.findings
    ADD COLUMN IF NOT EXISTS updated_at timestamp with time zone;

CREATE UNIQUE INDEX IF NOT EXISTS auditor_assignments_active_submission_unique
    ON public.auditor_assignments (submission_id)
    WHERE status IN ('PENDING', 'IN_PROGRESS');

CREATE UNIQUE INDEX IF NOT EXISTS evaluations_submission_id_type_unique
    ON public.evaluations (submission_id, type);

CREATE INDEX IF NOT EXISTS evaluations_submission_id_status_index
    ON public.evaluations (submission_id, status);

CREATE INDEX IF NOT EXISTS evaluations_assignment_id_index
    ON public.evaluations (assignment_id);

CREATE UNIQUE INDEX IF NOT EXISTS evaluation_templates_job_type_id_version_idx
    ON public.evaluation_templates (job_type_id, version);
