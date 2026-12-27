-- Local Docker test only. Synthetic allocations/ledger fixture are rolled back.
\set ON_ERROR_STOP on
BEGIN;
DO $$ BEGIN
 IF inet_server_addr() IS NOT NULL OR session_user<>'postgres'
 OR current_setting('application_name')<>'sanie-local-budget-test' THEN RAISE EXCEPTION 'LOCAL_TEST_ONLY'; END IF;
END $$;
INSERT INTO auth.users(id,instance_id,aud,role,email,encrypted_password,email_confirmed_at,raw_app_meta_data,raw_user_meta_data,created_at,updated_at)
VALUES('97000000-0000-4000-8000-000000000001','00000000-0000-0000-0000-000000000000','authenticated','authenticated','web-budget@example.test','x',now(),'{}','{}',now(),now());
INSERT INTO public.accounts(id,user_id,name,account_type,opening_balance,balance)
VALUES('97000000-0000-4000-8000-000000000011','97000000-0000-4000-8000-000000000001','Fixture','cash',100,100);
INSERT INTO public.categories(id,user_id,name,category_type,is_system)
VALUES('97000000-0000-4000-8000-000000000021','97000000-0000-4000-8000-000000000001','Food','expense',false);
INSERT INTO public.subcategories(id,user_id,category_id,name)
VALUES('97000000-0000-4000-8000-000000000022','97000000-0000-4000-8000-000000000001','97000000-0000-4000-8000-000000000021','Meals');
SET LOCAL ROLE authenticated;
SELECT set_config('request.jwt.claim.sub','97000000-0000-4000-8000-000000000001',true);
SELECT public.create_expense('97000000-0000-4000-8000-000000000031','97000000-0000-4000-8000-000000000011','97000000-0000-4000-8000-000000000021','97000000-0000-4000-8000-000000000022',25,current_date,'Synthetic spending','cash','97000000-0000-4000-8000-000000000041',1)->>'replayed';
DO $$ DECLARE p text; b jsonb; replay jsonb; aggregate jsonb; v bigint; request uuid; before_balance numeric; ledger_before text; BEGIN
 SELECT balance INTO before_balance FROM public.accounts WHERE id='97000000-0000-4000-8000-000000000011';
 SELECT md5(string_agg(to_jsonb(t)::text,'' ORDER BY id)) INTO ledger_before FROM public.transactions t WHERE user_id=auth.uid();
 FOREACH p IN ARRAY ARRAY['daily','weekly','monthly','yearly'] LOOP
  b:=public.create_budget(gen_random_uuid(),'97000000-0000-4000-8000-000000000021','97000000-0000-4000-8000-000000000022','Allocation '||p,100.01,p,current_date,current_date+30,80,gen_random_uuid(),1);
  IF b->'budget'->>'period'<>p THEN RAISE EXCEPTION 'PERIOD_NOT_PRESERVED'; END IF;
  -- All clients read the same canonical row; the mobile-compatible aggregate reads actual expense spending.
  aggregate:=public.budget_aggregate(ARRAY[(b->'budget'->>'id')::uuid],current_date,current_date+30,1);
  IF (aggregate->>'allocated_budget')::numeric IS DISTINCT FROM 100.01 OR (aggregate->>'unique_spent')::numeric IS DISTINCT FROM 25 OR (aggregate->>'remaining')::numeric IS DISTINCT FROM 75.01 THEN RAISE EXCEPTION 'ALLOCATION_SPENDING_TOTALS: %',aggregate; END IF;
  v:=(b->'budget'->>'version')::bigint;
  request:=gen_random_uuid();
  b:=public.update_budget((b->'budget'->>'id')::uuid,'97000000-0000-4000-8000-000000000021','97000000-0000-4000-8000-000000000022','Updated '||p,150.02,p,current_date,current_date+30,85,v,request,1);
  -- Reuse a distinct receipt per loop while checking identical replay once.
  IF p='daily' THEN
   replay:=public.update_budget((b->'budget'->>'id')::uuid,'97000000-0000-4000-8000-000000000021','97000000-0000-4000-8000-000000000022','Updated '||p,150.02,p,current_date,current_date+30,85,v,request,1);
   IF NOT (replay->>'replayed')::boolean THEN RAISE EXCEPTION 'REPLAY_FAILED'; END IF;
  END IF;
  aggregate:=public.budget_aggregate(ARRAY[(b->'budget'->>'id')::uuid],current_date,current_date+30,1);
  IF (aggregate->>'remaining')::numeric<>125.02 THEN RAISE EXCEPTION 'EDIT_TOTALS'; END IF;
  PERFORM public.archive_budget((b->'budget'->>'id')::uuid,(b->'budget'->>'version')::bigint,gen_random_uuid(),1);
  IF EXISTS(SELECT 1 FROM public.budgets WHERE id=(b->'budget'->>'id')::uuid AND is_active) THEN RAISE EXCEPTION 'ARCHIVE_FAILED'; END IF;
  IF (SELECT balance FROM public.accounts WHERE id='97000000-0000-4000-8000-000000000011')<>before_balance
  OR (SELECT md5(string_agg(to_jsonb(t)::text,'' ORDER BY id)) FROM public.transactions t WHERE user_id=auth.uid())<>ledger_before THEN RAISE EXCEPTION 'BUDGET_MUTATION_CHANGED_FINANCIAL_RECORDS'; END IF;
 END LOOP;
 RAISE NOTICE 'PASS all four budget periods, category/subcategory allocation, actual spending/remaining, edit/replay/archive, unchanged account balance and byte-identical ledger';
END $$;
RESET ROLE;
ROLLBACK;
