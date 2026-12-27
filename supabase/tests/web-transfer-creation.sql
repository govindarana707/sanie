-- Local Docker only. Synthetic fixtures and forced failure roll back together.
\set ON_ERROR_STOP on
BEGIN;
DO $$ BEGIN
 IF inet_server_addr() IS NOT NULL OR session_user<>'postgres'
 OR current_setting('application_name')<>'sanie-local-transfer-test' THEN RAISE EXCEPTION 'LOCAL_TEST_ONLY'; END IF;
END $$;
CREATE FUNCTION pg_temp.expect_failure(command text,expected text) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
 BEGIN EXECUTE command; EXCEPTION WHEN OTHERS THEN IF SQLERRM=expected THEN RETURN; END IF; RAISE; END;
 RAISE EXCEPTION 'Expected failure: %',expected;
END $$;
INSERT INTO auth.users(id,instance_id,aud,role,email,encrypted_password,email_confirmed_at,raw_app_meta_data,raw_user_meta_data,created_at,updated_at)
VALUES('99000000-0000-4000-8000-000000000001','00000000-0000-0000-0000-000000000000','authenticated','authenticated','web-transfer@example.test','x',now(),'{}','{}',now(),now());
INSERT INTO public.accounts(id,user_id,name,account_type,opening_balance,balance) VALUES
('99000000-0000-4000-8000-000000000011','99000000-0000-4000-8000-000000000001','Source','cash',100,100),
('99000000-0000-4000-8000-000000000012','99000000-0000-4000-8000-000000000001','Destination','bank',20,20);
INSERT INTO public.categories(id,user_id,name,category_type,is_system)
VALUES('99000000-0000-4000-8000-000000000021','99000000-0000-4000-8000-000000000001','Fee','expense',false);
-- Fail the destination rebuild after the source rebuild has succeeded.
CREATE FUNCTION pg_temp.reject_destination() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NEW.id='99000000-0000-4000-8000-000000000012' AND NEW.balance=46.01 THEN RAISE EXCEPTION 'FORCED_DESTINATION_FAILURE'; END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER web_transfer_failure BEFORE UPDATE OF balance ON public.accounts FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_destination();
SET LOCAL ROLE authenticated;
SELECT set_config('request.jwt.claim.sub','99000000-0000-4000-8000-000000000001',true);
DO $$ DECLARE call text; result jsonb; BEGIN
 call:=$q$SELECT public.create_transfer('99000000-0000-4000-8000-000000000031','99000000-0000-4000-8000-000000000011','99000000-0000-4000-8000-000000000012',25.01,0,null,current_date,'Web transfer','99000000-0000-4000-8000-000000000041',1)$q$;
 EXECUTE call INTO result;
 IF result->'transfer'->>'transaction_type'<>'transfer'
 OR (SELECT balance FROM public.accounts WHERE name='Source' AND user_id=auth.uid())<>74.99
 OR (SELECT balance FROM public.accounts WHERE name='Destination' AND user_id=auth.uid())<>45.01 THEN RAISE EXCEPTION 'TRANSFER_BALANCES'; END IF;
 EXECUTE call INTO result;
 IF NOT (result->>'replayed')::boolean THEN RAISE EXCEPTION 'REPLAY_MISSING'; END IF;
 PERFORM pg_temp.expect_failure(replace(call,',25.01,',',26.01,'),'IDEMPOTENCY_MISMATCH');
 PERFORM pg_temp.expect_failure(replace(replace(replace(call,'000000000031','000000000032'),'000000000041','000000000042'),',25.01,',',1000,'),'INSUFFICIENT_FUNDS');
 PERFORM pg_temp.expect_failure(replace(replace(replace(call,'000000000031','000000000033'),'000000000041','000000000043'),',25.01,',',1,'),'FORCED_DESTINATION_FAILURE');
 IF (SELECT count(*) FROM public.transactions WHERE user_id=auth.uid())<>1
 OR (SELECT balance FROM public.accounts WHERE name='Source' AND user_id=auth.uid())<>74.99
 OR (SELECT balance FROM public.accounts WHERE name='Destination' AND user_id=auth.uid())<>45.01
 OR EXISTS(SELECT 1 FROM public.transactions WHERE user_id=auth.uid() AND transaction_type IN ('income','expense'))
 THEN RAISE EXCEPTION 'DUPLICATE_PARTIAL_UPDATE_OR_MISCLASSIFICATION'; END IF;
 -- Existing fee support: principal stays a transfer; only the fee is an expense.
 PERFORM public.create_transfer('99000000-0000-4000-8000-000000000034','99000000-0000-4000-8000-000000000011','99000000-0000-4000-8000-000000000012',2,0.50,'99000000-0000-4000-8000-000000000021',current_date,'Fee transfer','99000000-0000-4000-8000-000000000044',1);
 IF (SELECT balance FROM public.accounts WHERE name='Source' AND user_id=auth.uid())<>72.49
 OR (SELECT balance FROM public.accounts WHERE name='Destination' AND user_id=auth.uid())<>47.01
 OR (SELECT coalesce(sum(amount),0) FROM public.transactions WHERE user_id=auth.uid() AND transaction_type='expense')<>0.50
 THEN RAISE EXCEPTION 'FEE_BALANCES_OR_CLASSIFICATION'; END IF;
 RAISE NOTICE 'PASS transfer balances, duplicate/replay, insufficient funds, atomic rollback of both balances and ledger, income/expense exclusion and fee classification';
END $$;
RESET ROLE;
ROLLBACK;
