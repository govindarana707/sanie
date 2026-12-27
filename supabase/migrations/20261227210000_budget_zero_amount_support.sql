alter table public.budgets
  drop constraint if exists budgets_amount_check;

alter table public.budgets
  add constraint budgets_amount_check check (amount >= 0);

create or replace function public.create_budget(
  p_id uuid,p_category uuid,p_subcategory uuid,p_name text,p_amount numeric,
  p_start date,p_end date,p_generation bigint
) returns jsonb language plpgsql security definer
set search_path=pg_catalog,public as $$
declare u uuid; b public.budgets%rowtype; clean_name text:=trim(p_name);
begin
  u:=public.sanie_require_generation(p_generation);
  if p_id is null or clean_name is null or char_length(clean_name) not between 1 and 100
     or p_amount is null or p_amount<0 or scale(p_amount)>2 or p_end<p_start then
    raise exception using errcode='P0001',message='VALIDATION_ERROR';
  end if;
  perform public.sanie_assert_budget_scope(p_category,p_subcategory,u);
  insert into public.budgets(id,user_id,category_id,subcategory_id,name,amount,start_date,end_date)
    values(p_id,u,p_category,p_subcategory,clean_name,p_amount,p_start,p_end)
    returning * into b;
  return to_jsonb(b);
exception
  when exclusion_violation then raise exception using errcode='P0001',message='BUDGET_SCOPE_OVERLAP';
end $$;

create or replace function public.create_budget(
  p_id uuid,p_category uuid,p_subcategory uuid,p_name text,p_amount numeric,
  p_period text,p_start date,p_end date,p_alert_threshold numeric,
  p_request uuid,p_generation bigint
) returns jsonb language plpgsql security definer
set search_path=pg_catalog,public as $$
declare
  u uuid; b public.budgets%rowtype; clean_name text:=trim(p_name);
  receipt sanie.budget_mutation_receipts%rowtype; payload jsonb;
begin
  u:=public.sanie_require_generation(p_generation);
  if p_id is null or p_request is null or clean_name is null
     or char_length(clean_name) not between 1 and 100
     or p_amount is null or p_amount<0 or scale(p_amount)>2
     or p_period not in ('daily','weekly','monthly','yearly')
     or p_end<p_start or p_alert_threshold not between 0 and 100 then
    raise exception using errcode='P0001',message='VALIDATION_ERROR';
  end if;
  payload:=jsonb_build_object('id',p_id,'category',p_category,'subcategory',p_subcategory,
    'name',clean_name,'amount',p_amount,'period',p_period,'start',p_start,
    'end',p_end,'alert_threshold',p_alert_threshold);
  select * into receipt from sanie.budget_mutation_receipts
    where user_id=u and request_id=p_request;
  if found then
    if receipt.operation<>'create_budget' or receipt.budget_id<>p_id or receipt.payload<>payload then
      raise exception using errcode='P0001',message='IDEMPOTENCY_MISMATCH';
    end if;
    return jsonb_build_object('budget',
      (select to_jsonb(x) from public.budgets x where x.id=p_id and x.user_id=u),
      'replayed',true);
  end if;
  if exists(select 1 from public.budgets where id=p_id) then
    raise exception using errcode='P0001',message='CONFLICT';
  end if;
  perform public.sanie_assert_budget_scope(p_category,p_subcategory,u);
  insert into public.budgets(id,user_id,category_id,subcategory_id,name,amount,
    period,start_date,end_date,alert_threshold)
  values(p_id,u,p_category,p_subcategory,clean_name,p_amount,p_period,p_start,p_end,p_alert_threshold)
  returning * into b;
  insert into sanie.budget_mutation_receipts(user_id,request_id,operation,budget_id,payload)
    values(u,p_request,'create_budget',p_id,payload);
  return jsonb_build_object('budget',to_jsonb(b),'replayed',false);
exception
  when exclusion_violation then raise exception using errcode='P0001',message='BUDGET_SCOPE_OVERLAP';
end $$;

create or replace function public.update_budget(
  p_id uuid,p_category uuid,p_subcategory uuid,p_name text,p_amount numeric,
  p_period text,p_start date,p_end date,p_alert_threshold numeric,
  p_base_version bigint,p_request uuid,p_generation bigint
) returns jsonb language plpgsql security definer
set search_path=pg_catalog,public as $$
declare
  u uuid; b public.budgets%rowtype; clean_name text:=trim(p_name);
  receipt sanie.budget_mutation_receipts%rowtype; payload jsonb;
begin
  u:=public.sanie_require_generation(p_generation);
  if p_id is null or p_request is null or p_base_version<1
     or clean_name is null or char_length(clean_name) not between 1 and 100
     or p_amount is null or p_amount<0 or scale(p_amount)>2
     or p_period not in ('daily','weekly','monthly','yearly')
     or p_end<p_start or p_alert_threshold not between 0 and 100 then
    raise exception using errcode='P0001',message='VALIDATION_ERROR';
  end if;
  payload:=jsonb_build_object('id',p_id,'category',p_category,'subcategory',p_subcategory,
    'name',clean_name,'amount',p_amount,'period',p_period,'start',p_start,
    'end',p_end,'alert_threshold',p_alert_threshold,'base_version',p_base_version);
  select * into receipt from sanie.budget_mutation_receipts
    where user_id=u and request_id=p_request;
  if found then
    if receipt.operation<>'update_budget' or receipt.budget_id<>p_id or receipt.payload<>payload then
      raise exception using errcode='P0001',message='IDEMPOTENCY_MISMATCH';
    end if;
    return jsonb_build_object('budget',
      (select to_jsonb(x) from public.budgets x where x.id=p_id and x.user_id=u),
      'replayed',true);
  end if;
  select * into b from public.budgets
    where id=p_id and user_id=u and deleted_at is null and is_active for update;
  if not found then raise exception using errcode='P0001',message='NOT_FOUND'; end if;
  if b.version<>p_base_version then raise exception using errcode='P0001',message='CONFLICT'; end if;
  perform public.sanie_assert_budget_scope(p_category,p_subcategory,u);
  update public.budgets set category_id=p_category,subcategory_id=p_subcategory,
    name=clean_name,amount=p_amount,period=p_period,start_date=p_start,end_date=p_end,
    alert_threshold=p_alert_threshold where id=p_id returning * into b;
  insert into sanie.budget_mutation_receipts(user_id,request_id,operation,budget_id,payload)
    values(u,p_request,'update_budget',p_id,payload);
  return jsonb_build_object('budget',to_jsonb(b),'replayed',false);
exception
  when exclusion_violation then raise exception using errcode='P0001',message='BUDGET_SCOPE_OVERLAP';
end $$;

create or replace function public.bulk_allocate_monthly_budgets(
  p_month text,
  p_items jsonb,
  p_request uuid,
  p_generation bigint
) returns jsonb
language plpgsql
security definer
set search_path = pg_catalog, public
as $$
declare
  u uuid;
  v_start date;
  v_end date;
  v_payload jsonb;
  v_receipt sanie.budget_bulk_receipts%rowtype;
  v_item jsonb;
  v_action text;
  v_id uuid;
  v_cat uuid;
  v_sub uuid;
  v_name text;
  v_amount numeric;
  v_threshold numeric;
  v_expected_version bigint;
  v_row public.budgets%rowtype;
  v_created int := 0;
  v_updated int := 0;
  v_budgets jsonb := '[]'::jsonb;
  v_result jsonb;
begin
  u := public.sanie_require_generation(p_generation);

  if p_request is null
     or p_month is null
     or p_month !~ '^[1-9]\d{3}-(0[1-9]|1[0-2])$'
     or p_items is null
     or jsonb_typeof(p_items) <> 'array'
     or jsonb_array_length(p_items) < 1
     or jsonb_array_length(p_items) > 500 then
    raise exception using errcode = 'P0001', message = 'VALIDATION_ERROR';
  end if;

  v_start := (p_month || '-01')::date;
  v_end := (date_trunc('month', v_start) + interval '1 month - 1 day')::date;

  v_payload := jsonb_build_object('month', p_month, 'items', p_items);
  select * into v_receipt
    from sanie.budget_bulk_receipts
   where user_id = u and request_id = p_request;

  if found then
    if v_receipt.payload <> v_payload then
      raise exception using errcode = 'P0001', message = 'IDEMPOTENCY_MISMATCH';
    end if;
    return v_receipt.result || jsonb_build_object('replayed', true);
  end if;

  for v_item in select * from jsonb_array_elements(p_items) loop
    if jsonb_typeof(v_item) <> 'object' then
      raise exception using errcode = 'P0001', message = 'VALIDATION_ERROR';
    end if;

    v_action := v_item->>'action';
    if v_action not in ('create', 'update') then
      raise exception using errcode = 'P0001', message = 'VALIDATION_ERROR';
    end if;

    begin
      v_id := (v_item->>'id')::uuid;
      v_cat := nullif(v_item->>'category_id', '')::uuid;
      v_sub := nullif(v_item->>'subcategory_id', '')::uuid;
      v_amount := (v_item->>'amount')::numeric;
      v_threshold := coalesce((v_item->>'alert_threshold')::numeric, 80);
      v_expected_version := case when v_action = 'update' then (v_item->>'expected_version')::bigint else null end;
    exception when others then
      raise exception using errcode = 'P0001', message = 'VALIDATION_ERROR';
    end;

    v_name := trim(coalesce(v_item->>'name', ''));
    if v_id is null
       or char_length(v_name) not between 1 and 100
       or v_amount is null or v_amount < 0 or scale(v_amount) > 2
       or v_threshold is null or v_threshold not between 0 and 100 then
      raise exception using errcode = 'P0001', message = 'VALIDATION_ERROR';
    end if;

    perform public.sanie_assert_budget_scope(v_cat, v_sub, u);

    if v_action = 'create' then
      if exists(select 1 from public.budgets where id = v_id) then
        raise exception using errcode = 'P0001', message = 'CONFLICT';
      end if;
      begin
        insert into public.budgets (
          id, user_id, category_id, subcategory_id, name, amount,
          period, start_date, end_date, alert_threshold
        ) values (
          v_id, u, v_cat, v_sub, v_name, v_amount,
          'monthly', v_start, v_end, v_threshold
        ) returning * into v_row;
      exception when exclusion_violation then
        raise exception using errcode = 'P0001', message = 'BUDGET_SCOPE_OVERLAP';
      end;
      v_created := v_created + 1;
    else
      if v_expected_version is null or v_expected_version < 1 then
        raise exception using errcode = 'P0001', message = 'VALIDATION_ERROR';
      end if;
      select * into v_row
        from public.budgets
       where id = v_id and user_id = u and deleted_at is null and is_active
       for update;
      if not found then
        raise exception using errcode = 'P0001', message = 'NOT_FOUND';
      end if;
      if v_row.version <> v_expected_version then
        raise exception using errcode = 'P0001', message = 'CONFLICT';
      end if;
      if v_row.period <> 'monthly' or v_row.start_date <> v_start or v_row.end_date <> v_end then
        raise exception using errcode = 'P0001', message = 'VALIDATION_ERROR';
      end if;
      begin
        update public.budgets
           set category_id = v_cat,
               subcategory_id = v_sub,
               name = v_name,
               amount = v_amount,
               alert_threshold = v_threshold
         where id = v_id
         returning * into v_row;
      exception when exclusion_violation then
        raise exception using errcode = 'P0001', message = 'BUDGET_SCOPE_OVERLAP';
      end;
      v_updated := v_updated + 1;
    end if;

    v_budgets := v_budgets || jsonb_build_array(jsonb_build_object(
      'id', v_row.id,
      'version', v_row.version
    ));
  end loop;

  v_result := jsonb_build_object(
    'month', p_month,
    'created_count', v_created,
    'updated_count', v_updated,
    'budgets', v_budgets
  );

  insert into sanie.budget_bulk_receipts (user_id, request_id, payload, result)
  values (u, p_request, v_payload, v_result);

  return v_result || jsonb_build_object('replayed', false);
end;
$$;
