create table if not exists sanie.budget_bulk_receipts (
  user_id uuid not null references public.profiles(id) on delete cascade,
  request_id uuid not null,
  payload jsonb not null,
  result jsonb not null,
  created_at timestamptz not null default now(),
  primary key (user_id, request_id)
);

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
       or v_amount is null or v_amount <= 0 or scale(v_amount) > 2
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

revoke all on table sanie.budget_bulk_receipts from public, anon, authenticated;
revoke execute on function public.bulk_allocate_monthly_budgets(text, jsonb, uuid, bigint) from public, anon;
grant execute on function public.bulk_allocate_monthly_budgets(text, jsonb, uuid, bigint) to authenticated;
