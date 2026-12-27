-- Local Docker test only. Synthetic bulk allocation fixture is rolled back.
\set ON_ERROR_STOP on
BEGIN;
DO $$ BEGIN
  IF inet_server_addr() IS NOT NULL OR session_user <> 'postgres' THEN
    RAISE EXCEPTION 'LOCAL_TEST_ONLY';
  END IF;
END $$;

INSERT INTO auth.users(id, instance_id, aud, role, email, encrypted_password, email_confirmed_at, raw_app_meta_data, raw_user_meta_data, created_at, updated_at)
VALUES('98000000-0000-4000-8000-000000000001', '00000000-0000-0000-0000-000000000000', 'authenticated', 'authenticated', 'bulk-excel@example.test', 'x', now(), '{}', '{}', now(), now());

INSERT INTO public.accounts(id, user_id, name, account_type, opening_balance, balance)
VALUES('98000000-0000-4000-8000-000000000011', '98000000-0000-4000-8000-000000000001', 'Cash', 'cash', 500, 500);

INSERT INTO public.categories(id, user_id, name, category_type, is_system)
VALUES
  ('98000000-0000-4000-8000-000000000021', '98000000-0000-4000-8000-000000000001', 'Food', 'expense', false),
  ('98000000-0000-4000-8000-000000000022', '98000000-0000-4000-8000-000000000001', 'Travel', 'expense', false);

INSERT INTO public.subcategories(id, user_id, category_id, name)
VALUES('98000000-0000-4000-8000-000000000031', '98000000-0000-4000-8000-000000000001', '98000000-0000-4000-8000-000000000021', 'Groceries');

SET LOCAL ROLE authenticated;
SELECT set_config('request.jwt.claim.sub', '98000000-0000-4000-8000-000000000001', true);

DO $$
DECLARE
  res jsonb;
  replay jsonb;
  b1_id uuid := '98000000-0000-4000-8000-000000000101';
  b2_id uuid := '98000000-0000-4000-8000-000000000102';
  b3_id uuid := '98000000-0000-4000-8000-000000000103';
  req1 uuid := '98000000-0000-4000-8000-000000000201';
  req2 uuid := '98000000-0000-4000-8000-000000000202';
  req3 uuid := '98000000-0000-4000-8000-000000000203';
  items jsonb;
  before_bal numeric;
  tx_count int;
BEGIN
  SELECT balance INTO before_bal FROM public.accounts WHERE id = '98000000-0000-4000-8000-000000000011';
  SELECT count(*) INTO tx_count FROM public.transactions WHERE user_id = auth.uid();

  items := jsonb_build_array(
    jsonb_build_object('action','create','id',b1_id,'category_id','98000000-0000-4000-8000-000000000021','subcategory_id','98000000-0000-4000-8000-000000000031','name','Food - Groceries','amount','1200.50','alert_threshold',80),
    jsonb_build_object('action','create','id',b2_id,'category_id','98000000-0000-4000-8000-000000000022','subcategory_id',null,'name','Travel','amount','800.00','alert_threshold',80)
  );

  res := public.bulk_allocate_monthly_budgets('2026-12', items, req1, 1);
  IF (res->>'created_count')::int <> 2 OR (res->>'updated_count')::int <> 0 OR (res->>'replayed')::boolean THEN
    RAISE EXCEPTION 'UNEXPECTED_CREATE_RESULT: %', res;
  END IF;

  replay := public.bulk_allocate_monthly_budgets('2026-12', items, req1, 1);
  IF NOT (replay->>'replayed')::boolean THEN
    RAISE EXCEPTION 'REPLAY_FAILED';
  END IF;

  -- Update b1 and verify atomic rollback if second item is invalid
  BEGIN
    PERFORM public.bulk_allocate_monthly_budgets(
      '2026-12',
      jsonb_build_array(
        jsonb_build_object('action','update','id',b1_id,'category_id','98000000-0000-4000-8000-000000000021','subcategory_id','98000000-0000-4000-8000-000000000031','name','Food - Groceries','amount','1500.00','alert_threshold',80,'expected_version',1),
        jsonb_build_object('action','create','id',b3_id,'category_id','98000000-0000-4000-8000-000000000022','subcategory_id',null,'name','Duplicate Travel','amount','100.00','alert_threshold',80)
      ),
      req2,
      1
    );
    RAISE EXCEPTION 'EXPECTED_OVERLAP_FAILURE';
  EXCEPTION WHEN OTHERS THEN
    IF SQLERRM <> 'BUDGET_SCOPE_OVERLAP' THEN
      RAISE EXCEPTION 'WRONG_ATOMIC_ERROR: %', SQLERRM;
    END IF;
  END;

  -- Verify b1 was NOT updated (rolled back atomically)
  IF (SELECT amount FROM public.budgets WHERE id = b1_id) <> 1200.50 THEN
    RAISE EXCEPTION 'ATOMIC_ROLLBACK_FAILED';
  END IF;

  -- Valid update of b1
  res := public.bulk_allocate_monthly_budgets(
    '2026-12',
    jsonb_build_array(
      jsonb_build_object('action','update','id',b1_id,'category_id','98000000-0000-4000-8000-000000000021','subcategory_id','98000000-0000-4000-8000-000000000031','name','Food - Groceries','amount','1500.00','alert_threshold',80,'expected_version',1)
    ),
    req3,
    1
  );
  IF (res->>'updated_count')::int <> 1 OR (SELECT amount FROM public.budgets WHERE id = b1_id) <> 1500.00 THEN
    RAISE EXCEPTION 'UPDATE_FAILED';
  END IF;

  IF (SELECT balance FROM public.accounts WHERE id = '98000000-0000-4000-8000-000000000011') <> before_bal
     OR (SELECT count(*) FROM public.transactions WHERE user_id = auth.uid()) <> tx_count THEN
    RAISE EXCEPTION 'FINANCIAL_RECORDS_MODIFIED';
  END IF;

  RAISE NOTICE 'PASS atomic bulk_allocate_monthly_budgets: create, replay, atomic rollback, update, unchanged account balance and transactions';
END $$;

RESET ROLE;
ROLLBACK;
