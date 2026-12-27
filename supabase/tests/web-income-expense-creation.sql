-- Run ONLY via docker exec against the local SanIE acceptance container.
-- Synthetic fixtures, DDL and forced failure are all rolled back.
\set ON_ERROR_STOP on
BEGIN;
DO $$ BEGIN
 IF inet_server_addr() IS NOT NULL OR session_user<>'postgres'
    OR current_setting('application_name')<>'sanie-local-web-creation-test' THEN
   RAISE EXCEPTION 'LOCAL_TEST_ONLY';
 END IF;
END $$;
CREATE FUNCTION pg_temp.expect_failure(command text,expected text) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
 BEGIN EXECUTE command;
 EXCEPTION WHEN OTHERS THEN IF SQLERRM=expected OR SQLSTATE=expected THEN RETURN; END IF; RAISE;
 END;
 RAISE EXCEPTION 'Expected failure: %',expected;
END $$;
INSERT INTO auth.users(id,instance_id,aud,role,email,encrypted_password,email_confirmed_at,raw_app_meta_data,raw_user_meta_data,created_at,updated_at) VALUES
('98000000-0000-4000-8000-000000000001','00000000-0000-0000-0000-000000000000','authenticated','authenticated','web-create-a@example.test','x',now(),'{}','{}',now(),now()),
('98000000-0000-4000-8000-000000000002','00000000-0000-0000-0000-000000000000','authenticated','authenticated','web-create-b@example.test','x',now(),'{}','{}',now(),now());
INSERT INTO public.accounts(id,user_id,name,account_type,opening_balance,balance) VALUES
('98000000-0000-4000-8000-000000000011','98000000-0000-4000-8000-000000000001','Web fixture','cash',100,100),
('98000000-0000-4000-8000-000000000012','98000000-0000-4000-8000-000000000002','Other owner','cash',100,100);
INSERT INTO public.categories(id,user_id,name,category_type,is_system) VALUES
('98000000-0000-4000-8000-000000000021','98000000-0000-4000-8000-000000000001','Web Income','income',false),
('98000000-0000-4000-8000-000000000022','98000000-0000-4000-8000-000000000001','Web Expense','expense',false);
-- Force a failure during balance rebuild, after the ledger INSERT.
CREATE FUNCTION pg_temp.reject_fixture_balance() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.id='98000000-0000-4000-8000-000000000011' AND NEW.balance=124.98 THEN
   RAISE EXCEPTION 'FORCED_BALANCE_FAILURE';
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER web_creation_test_failure BEFORE UPDATE OF balance ON public.accounts
 FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_fixture_balance();
SET LOCAL ROLE authenticated;
SELECT set_config('request.jwt.claim.sub','98000000-0000-4000-8000-000000000001',true);
DO $$ DECLARE income text; expense text; result jsonb; BEGIN
 income:=$q$SELECT public.create_income('98000000-0000-4000-8000-000000000031','98000000-0000-4000-8000-000000000011','98000000-0000-4000-8000-000000000021',null,25,current_date,'Web income','cash','98000000-0000-4000-8000-000000000041',1)$q$;
 expense:=$q$SELECT public.create_expense('98000000-0000-4000-8000-000000000032','98000000-0000-4000-8000-000000000011','98000000-0000-4000-8000-000000000022',null,0.01,current_date,'Web expense','cash','98000000-0000-4000-8000-000000000042',1)$q$;
 EXECUTE income INTO result;
 IF (result->>'account_balance')::numeric<>125 THEN RAISE EXCEPTION 'INCOME_BALANCE'; END IF;
 EXECUTE income INTO result;
 IF NOT (result->>'replayed')::boolean OR (result->>'account_balance')::numeric<>125 THEN RAISE EXCEPTION 'INCOME_REPLAY'; END IF;
 EXECUTE expense INTO result;
 IF (result->>'account_balance')::numeric<>124.99 THEN RAISE EXCEPTION 'EXPENSE_BALANCE'; END IF;
 EXECUTE expense INTO result;
 IF NOT (result->>'replayed')::boolean THEN RAISE EXCEPTION 'EXPENSE_REPLAY'; END IF;
 PERFORM pg_temp.expect_failure(replace(income,',25,',',26,'),'IDEMPOTENCY_MISMATCH');
 PERFORM pg_temp.expect_failure(replace(income,',1)',',2)'),'DATA_GENERATION_MISMATCH');
 PERFORM pg_temp.expect_failure(replace(income,',1)',',null)'),'DATA_GENERATION_MISMATCH');
 PERFORM pg_temp.expect_failure($q$INSERT INTO public.transactions(id,user_id) VALUES ('98000000-0000-4000-8000-000000000039','98000000-0000-4000-8000-000000000001')$q$,'42501');
 PERFORM pg_temp.expect_failure(replace(replace(expense,'000000000032','000000000033'),'000000000042','000000000043'),'FORCED_BALANCE_FAILURE');
 PERFORM pg_temp.expect_failure(replace(replace(replace(expense,'000000000032','000000000034'),'000000000042','000000000044'),',0.01,',',999,'),'INSUFFICIENT_FUNDS');
 PERFORM pg_temp.expect_failure(replace(replace(replace(expense,'000000000032','000000000035'),'000000000042','000000000045'),'000000000011','000000000012'),'FORBIDDEN_REFERENCE');
 IF (SELECT count(*) FROM public.transactions WHERE user_id=auth.uid())<>2
 OR (SELECT balance FROM public.accounts WHERE id='98000000-0000-4000-8000-000000000011')<>124.99
 OR (SELECT sum(CASE transaction_type WHEN 'income' THEN amount ELSE -amount END) FROM public.transactions WHERE user_id=auth.uid())<>24.99
 THEN RAISE EXCEPTION 'PARTIAL_OR_DUPLICATE_FINANCIAL_UPDATE'; END IF;
 IF EXISTS(SELECT 1 FROM public.accounts WHERE id='98000000-0000-4000-8000-000000000012') THEN RAISE EXCEPTION 'RLS_OWNER_LEAK'; END IF;
 RAISE NOTICE 'PASS income/expense, exact balances, replay, mismatch, generation, funds, ownership, RLS and atomic rollback after ledger insert';
END $$;
SET LOCAL ROLE anon;
SELECT pg_temp.expect_failure($q$SELECT public.create_income('98000000-0000-4000-8000-000000000038','98000000-0000-4000-8000-000000000011','98000000-0000-4000-8000-000000000021',null,25,current_date,'Denied','cash','98000000-0000-4000-8000-000000000048',1)$q$,'42501');
RESET ROLE;
ROLLBACK;
