-- JustWait database for Supabase (PostgreSQL)
-- Run this whole file once in Supabase Dashboard > SQL Editor.

create table if not exists public.profiles (
  id uuid primary key references auth.users(id) on delete cascade,
  full_name text not null,
  university_id text unique,
  role text not null default 'student' check (role in ('student','staff')),
  service_key text,
  created_at timestamptz not null default now()
);

create table if not exists public.queues (
  queue_key text primary key,
  service_key text not null check (service_key in ('affairs','it','advising')),
  name text not null,
  description text not null,
  ticket_prefix text not null,
  advisor_name text,
  advisor_user_id uuid references auth.users(id)
);

create table if not exists public.queue_counters (
  queue_key text not null references public.queues(queue_key) on delete cascade,
  queue_date date not null,
  last_number integer not null default 0,
  primary key (queue_key, queue_date)
);

create table if not exists public.tickets (
  id uuid primary key default gen_random_uuid(),
  queue_key text not null references public.queues(queue_key),
  student_id uuid not null references auth.users(id) on delete cascade,
  queue_date date not null default (timezone('Africa/Cairo', now())::date),
  ticket_number text not null,
  queue_order integer not null,
  status text not null default 'Waiting'
    check (status in ('Waiting','Skipped','Now serving','Completed','Absent')),
  created_at timestamptz not null default now(),
  updated_at timestamptz not null default now(),
  unique(queue_key, queue_date, ticket_number)
);

create index if not exists tickets_queue_order_idx
  on public.tickets(queue_key, queue_date, queue_order);

create unique index if not exists one_active_ticket_per_student_queue
  on public.tickets(student_id, queue_key)
  where status in ('Waiting','Skipped','Now serving');

-- Demo queue setup: Student Affairs, IT, and five advisor queues.
insert into public.queues(queue_key,service_key,name,description,ticket_prefix,advisor_name)
values
 ('affairs','affairs','Student Affairs','Enrollment, student records, and general student services.','A',null),
 ('it','it','IT Support','Accounts, campus Wi-Fi, software, and technical assistance.','IT',null),
 ('advisor_1','advising','Academic Advising','Course planning, degree progress, and academic guidance.','ADV','Advisor 1'),
 ('advisor_2','advising','Academic Advising','Course planning, degree progress, and academic guidance.','ADV','Advisor 2'),
 ('advisor_3','advising','Academic Advising','Course planning, degree progress, and academic guidance.','ADV','Advisor 3'),
 ('advisor_4','advising','Academic Advising','Course planning, degree progress, and academic guidance.','ADV','Advisor 4'),
 ('advisor_5','advising','Academic Advising','Course planning, degree progress, and academic guidance.','ADV','Advisor 5')
on conflict(queue_key) do nothing;

alter table public.profiles enable row level security;
alter table public.queues enable row level security;
alter table public.queue_counters enable row level security;
alter table public.tickets enable row level security;

create or replace function public.is_justwait_staff()
returns boolean
language sql
security definer
set search_path = public
as $$
  select exists(select 1 from public.profiles where id = auth.uid() and role = 'staff');
$$;

drop policy if exists "Profiles readable by owner or staff" on public.profiles;
create policy "Profiles readable by owner or staff" on public.profiles
for select to authenticated
using (id = auth.uid() or public.is_justwait_staff());

drop policy if exists "Students create own profile" on public.profiles;
create policy "Students create own profile" on public.profiles
for insert to authenticated
with check (id = auth.uid() and role = 'student');

drop policy if exists "Queues visible to everyone" on public.queues;
create policy "Queues visible to everyone" on public.queues
for select to anon, authenticated using (true);

drop policy if exists "Students and assigned staff read tickets" on public.tickets;
create policy "Students and assigned staff read tickets" on public.tickets
for select to authenticated
using (
  student_id = auth.uid()
  or exists (
    select 1 from public.profiles p
    join public.queues q on q.queue_key = tickets.queue_key
    where p.id = auth.uid() and p.role = 'staff'
      and (
        (p.service_key in ('affairs','it') and q.service_key = p.service_key)
        or q.advisor_user_id = auth.uid()
      )
  )
);

-- Queue operations happen through database functions, not direct browser writes.
revoke insert, update, delete on public.tickets from anon, authenticated;
revoke all on public.queue_counters from anon, authenticated;

create or replace function public.join_queue(p_queue_key text)
returns json
language plpgsql
security definer
set search_path = public
as $$
declare
  v_user uuid := auth.uid();
  v_date date := timezone('Africa/Cairo', now())::date;
  v_queue public.queues%rowtype;
  v_existing public.tickets%rowtype;
  v_number integer;
  v_order integer;
  v_ticket public.tickets%rowtype;
begin
  if v_user is null then raise exception 'Please sign in first.'; end if;
  select * into v_queue from public.queues where queue_key = p_queue_key;
  if not found then raise exception 'Queue not found.'; end if;

  select * into v_existing from public.tickets
   where student_id = v_user and queue_key = p_queue_key
     and status in ('Waiting','Skipped','Now serving')
   order by created_at desc limit 1;
  if found then
    return json_build_object('ticket_id',v_existing.id,'ticket_number',v_existing.ticket_number,'existing',true);
  end if;

  insert into public.queue_counters(queue_key,queue_date,last_number)
  values(p_queue_key,v_date,0) on conflict(queue_key,queue_date) do nothing;
  update public.queue_counters set last_number = last_number + 1
   where queue_key = p_queue_key and queue_date = v_date
   returning last_number into v_number;

  select coalesce(max(queue_order),0)+1 into v_order
    from public.tickets where queue_key = p_queue_key and queue_date = v_date;

  insert into public.tickets(queue_key,student_id,queue_date,ticket_number,queue_order)
  values(p_queue_key,v_user,v_date,v_queue.ticket_prefix || '-' || lpad(v_number::text,3,'0'),v_order)
  returning * into v_ticket;

  return json_build_object('ticket_id',v_ticket.id,'ticket_number',v_ticket.ticket_number,'existing',false);
end;
$$;

create or replace function public.call_next(p_queue_key text)
returns json
language plpgsql
security definer
set search_path = public
as $$
declare
  v_user uuid := auth.uid();
  v_profile public.profiles%rowtype;
  v_queue public.queues%rowtype;
  v_ticket public.tickets%rowtype;
  v_date date := timezone('Africa/Cairo', now())::date;
begin
  select * into v_profile from public.profiles where id = v_user and role = 'staff';
  if not found then raise exception 'Staff access required.'; end if;
  select * into v_queue from public.queues where queue_key = p_queue_key;
  if not found then raise exception 'Queue not found.'; end if;
  if not (
    (v_profile.service_key in ('affairs','it') and v_profile.service_key = v_queue.service_key)
    or v_queue.advisor_user_id = v_user
  ) then raise exception 'You cannot manage this queue.'; end if;

  if exists(select 1 from public.tickets where queue_key=p_queue_key and queue_date=v_date and status='Now serving') then
    raise exception 'Complete or mark the current ticket absent first.';
  end if;

  select * into v_ticket from public.tickets
   where queue_key=p_queue_key and queue_date=v_date and status in ('Waiting','Skipped')
   order by queue_order limit 1 for update;
  if not found then raise exception 'There are no waiting tickets.'; end if;

  update public.tickets set status='Now serving',updated_at=now() where id=v_ticket.id returning * into v_ticket;
  return json_build_object('ticket_id',v_ticket.id,'ticket_number',v_ticket.ticket_number);
end;
$$;

create or replace function public.update_ticket_status(p_ticket_id uuid, p_status text)
returns json
language plpgsql
security definer
set search_path = public
as $$
declare
  v_user uuid := auth.uid();
  v_profile public.profiles%rowtype;
  v_ticket public.tickets%rowtype;
  v_queue public.queues%rowtype;
  v_max integer;
begin
  if p_status not in ('Skipped','Completed','Absent') then raise exception 'Invalid ticket status.'; end if;
  select * into v_profile from public.profiles where id=v_user and role='staff';
  if not found then raise exception 'Staff access required.'; end if;
  select * into v_ticket from public.tickets where id=p_ticket_id;
  if not found then raise exception 'Ticket not found.'; end if;
  select * into v_queue from public.queues where queue_key=v_ticket.queue_key;
  if not (
    (v_profile.service_key in ('affairs','it') and v_profile.service_key=v_queue.service_key)
    or v_queue.advisor_user_id=v_user
  ) then raise exception 'You cannot manage this queue.'; end if;

  if v_ticket.status not in ('Waiting','Skipped','Now serving') then raise exception 'Ticket is no longer active.'; end if;
  if p_status='Completed' and v_ticket.status <> 'Now serving' then raise exception 'Only the current ticket can be completed.'; end if;
  if p_status='Skipped' and v_ticket.status not in ('Waiting','Skipped') then raise exception 'Only a waiting ticket can be skipped.'; end if;

  if p_status='Skipped' then
    select coalesce(max(queue_order),0)+1 into v_max
      from public.tickets where queue_key=v_ticket.queue_key and queue_date=v_ticket.queue_date;
    update public.tickets set status=p_status,queue_order=v_max,updated_at=now() where id=p_ticket_id;
  else
    update public.tickets set status=p_status,updated_at=now() where id=p_ticket_id;
  end if;
  return json_build_object('ticket_id',p_ticket_id,'status',p_status);
end;
$$;


create or replace function public.get_queue_stats(p_queue_key text)
returns json
language sql
security definer
set search_path = public
as $$
  select json_build_object(
    'waiting', count(*) filter (where status in ('Waiting','Skipped')),
    'serving', count(*) filter (where status='Now serving')
  )
  from public.tickets
  where queue_key=p_queue_key
    and queue_date=timezone('Africa/Cairo',now())::date
    and status in ('Waiting','Skipped','Now serving');
$$;

create or replace function public.get_ticket_position(p_ticket_id uuid)
returns integer
language plpgsql
security definer
set search_path = public
as $$
declare v_ticket public.tickets%rowtype;
declare v_position integer;
begin
  select * into v_ticket from public.tickets
   where id=p_ticket_id and student_id=auth.uid();
  if not found then raise exception 'Ticket not found.'; end if;
  if v_ticket.status not in ('Waiting','Skipped') then return null; end if;
  select count(*) into v_position from public.tickets
   where queue_key=v_ticket.queue_key and queue_date=v_ticket.queue_date
     and status in ('Waiting','Skipped') and queue_order<=v_ticket.queue_order;
  return v_position;
end;
$$;

grant execute on function public.join_queue(text) to authenticated;
grant execute on function public.call_next(text) to authenticated;
grant execute on function public.update_ticket_status(uuid,text) to authenticated;

grant execute on function public.get_queue_stats(text) to anon, authenticated;
grant execute on function public.get_ticket_position(uuid) to authenticated;
