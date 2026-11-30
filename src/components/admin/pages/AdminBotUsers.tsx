"use client";

import Link from "next/link";
import { useEffect, useState } from "react";
import { useApi } from "@/lib/client";
import { StatusBadge } from "@/components/ui";
import { ArrowDown, Messages, SearchNormal1 } from "@/components/icons";
import { formatPhoneDisplay } from "@/lib/display";
import { AdminError, AdminLoading, AdminTitle, Empty, fmtDateTime } from "../shared";

type BotUser = {
  id: string;
  name: string;
  firstName: string | null;
  lastName: string | null;
  username: string | null;
  tgUserId: string | null;
  lang: string | null;
  phone: string | null;
  phoneSource: "telegram" | "site" | null;
  phoneAskedAt: string | null;
  messages: number;
  unread: number;
  status: string;
  lastText: string | null;
  user: { id: string; name: string | null; phone: string | null } | null;
  createdAt: string;
  lastAt: string;
};
type Resp = { total: number; withPhone: number; perPage: number; items: BotUser[] };

const initial = (s: string) => s.replace(/[^\p{L}\d]/gu, "").slice(0, 1).toUpperCase() || "?";

/** Telefon: tel: havola yoki «—» + qisqa izoh (so‘ralmagan / kutilmoqda) */
function Phone({ u }: { u: BotUser }) {
  if (u.phone)
    return (
      <span className="flex flex-col">
        <a href={`tel:${u.phone}`} className="whitespace-nowrap t-body-m text-ink hover:text-maroon">
          {formatPhoneDisplay(u.phone)}
        </a>
        <span className="text-[11px] text-ink-2">{u.phoneSource === "telegram" ? "botda yuborgan" : "saytdagi hisobidan"}</span>
      </span>
    );
  return (
    <span className="flex flex-col">
      <span className="t-body-m text-ink-2">—</span>
      <span className="text-[11px] text-ink-2">{u.phoneAskedAt ? "so‘ralgan, kutilmoqda" : "so‘ralmagan"}</span>
    </span>
  );
}

function Username({ u }: { u: BotUser }) {
  return u.username ? (
    <a href={`https://t.me/${u.username}`} target="_blank" rel="noopener noreferrer" className="break-words t-body-m text-[#1c7fb0] hover:underline">
      @{u.username}
    </a>
  ) : (
    <span className="t-body-m text-ink-2">—</span>
  );
}

function SiteProfile({ u }: { u: BotUser }) {
  if (!u.user) return <span className="t-body-s text-ink-2">—</span>;
  return (
    <Link href={`/admin/foydalanuvchilar/k/?id=${u.user.id}`} className="t-body-s text-maroon hover:underline">
      {u.user.name || formatPhoneDisplay(u.user.phone) || "Profil"}
    </Link>
  );
}

function Badges({ u }: { u: BotUser }) {
  return (
    <>
      {u.unread > 0 && <StatusBadge tone="maroon">{u.unread} yangi</StatusBadge>}
      {u.status === "closed" && <StatusBadge tone="muted">Yopilgan</StatusBadge>}
      {u.lang && <span className="rounded-full bg-bg-soft px-2 py-0.5 text-[11px] uppercase leading-[1.5] text-ink-2">{u.lang}</span>}
    </>
  );
}

export function AdminBotUsers() {
  const [q, setQ] = useState("");
  const [query, setQuery] = useState("");
  const [page, setPage] = useState(1);
  useEffect(() => {
    const t = window.setTimeout(() => (setQuery(q.trim()), setPage(1)), 300);
    return () => window.clearTimeout(t);
  }, [q]);
  const { data, loading, error, reload } = useApi<Resp>(`/api/admin/bot-users?${new URLSearchParams({ q: query, page: String(page) })}`);
  const per = data?.perPage ?? 40;

  return (
    <>
      <AdminTitle
        title="Bot foydalanuvchilari"
        sub={data ? `Telegram support botga yozganlar: jami ${data.total} ta · telefon raqami bor: ${data.withPhone} ta` : "Telegram support botga yozganlar"}
        right={
          <a href={`/api/admin/bot-users.csv?${new URLSearchParams({ q: query })}`} download className="btn btn-secondary btn-sm self-start sm:self-auto">
            <ArrowDown size={16} /> CSV yuklab olish
          </a>
        }
      />
      <label className="mb-5 flex h-11 items-center gap-2.5 rounded-full border border-line bg-bg-base px-4 focus-within:border-maroon/55">
        <SearchNormal1 size={17} className="shrink-0 text-ink-2" />
        <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Ism, @username yoki telefon" className="h-full min-w-0 flex-1 bg-transparent t-body-m outline-none" />
      </label>

      {loading && !data ? (
        <AdminLoading />
      ) : !data ? (
        <AdminError message={error?.message} onRetry={() => reload()} />
      ) : data.items.length === 0 ? (
        <Empty>{query ? "Hech kim topilmadi" : "Hali hech kim botga yozmagan"}</Empty>
      ) : (
        <>
          {/* Keng ekran: jadval (1024px da ustunlar sig‘maydi — kartochkalar) */}
          <div className="hidden overflow-x-auto rounded-panel border border-line xl:block">
            <table className="w-full text-left">
              <thead className="bg-bg-soft t-body-s text-ink-2">
                <tr>
                  <th className="px-4 py-3 font-medium">Ism</th>
                  <th className="px-4 py-3 font-medium">Username</th>
                  <th className="px-4 py-3 font-medium">Telefon</th>
                  <th className="px-4 py-3 font-medium">Saytdagi profil</th>
                  <th className="px-4 py-3 text-center font-medium">Xabarlar</th>
                  <th className="px-4 py-3 font-medium">Birinchi / oxirgi</th>
                  <th className="px-4 py-3" />
                </tr>
              </thead>
              <tbody className="divide-y divide-line">
                {data.items.map((u) => (
                  <tr key={u.id} className="align-top transition-colors hover:bg-bg-soft/60">
                    <td className="px-4 py-3">
                      <div className="flex items-start gap-3">
                        <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-[#229ED9]/12 t-nav text-[#1c7fb0]">{initial(u.name)}</span>
                        <div className="flex min-w-0 max-w-[260px] flex-col gap-1">
                          <span className="t-title text-ink">{u.name}</span>
                          <span className="flex flex-wrap gap-1.5">
                            <Badges u={u} />
                          </span>
                          {u.lastText && <span className="truncate t-body-s text-ink-2" title={u.lastText}>{u.lastText}</span>}
                        </div>
                      </div>
                    </td>
                    <td className="px-4 py-3">
                      <Username u={u} />
                    </td>
                    <td className="px-4 py-3">
                      <Phone u={u} />
                    </td>
                    <td className="px-4 py-3">
                      <SiteProfile u={u} />
                    </td>
                    <td className="px-4 py-3 text-center t-body-m text-ink">{u.messages}</td>
                    <td className="whitespace-nowrap px-4 py-3 t-body-s text-ink-2">
                      <div>{fmtDateTime(u.createdAt)}</div>
                      <div className="text-ink">{fmtDateTime(u.lastAt)}</div>
                    </td>
                    <td className="px-4 py-3 text-right">
                      <Link href={`/admin/chatlar/?id=${u.id}`} className="btn btn-secondary btn-sm whitespace-nowrap">
                        <Messages size={15} /> Chatni ochish
                      </Link>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {/* Telefon/planshet/noutbuk: kartochkalar */}
          <ul className="grid gap-3 md:grid-cols-2 xl:hidden">
            {data.items.map((u) => (
              <li key={u.id} className="flex flex-col gap-3 rounded-panel border border-line bg-bg-base p-4">
                <div className="flex items-start gap-3">
                  <span className="flex size-10 shrink-0 items-center justify-center rounded-full bg-[#229ED9]/12 t-nav text-[#1c7fb0]">{initial(u.name)}</span>
                  <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <span className="break-words t-title text-ink">{u.name}</span>
                    <Username u={u} />
                    <span className="flex flex-wrap gap-1.5">
                      <Badges u={u} />
                    </span>
                  </div>
                </div>
                <dl className="grid grid-cols-2 gap-x-3 gap-y-2.5">
                  <div className="min-w-0">
                    <dt className="text-[11px] text-ink-2">Telefon</dt>
                    <dd>
                      <Phone u={u} />
                    </dd>
                  </div>
                  <div className="min-w-0">
                    <dt className="text-[11px] text-ink-2">Saytdagi profil</dt>
                    <dd className="break-words">
                      <SiteProfile u={u} />
                    </dd>
                  </div>
                  <div>
                    <dt className="text-[11px] text-ink-2">Birinchi yozgan</dt>
                    <dd className="t-body-s text-ink">{fmtDateTime(u.createdAt)}</dd>
                  </div>
                  <div>
                    <dt className="text-[11px] text-ink-2">Oxirgi yozgan</dt>
                    <dd className="t-body-s text-ink">{fmtDateTime(u.lastAt)}</dd>
                  </div>
                </dl>
                {u.lastText && <p className="line-clamp-2 break-words rounded-input bg-bg-soft px-3 py-2 t-body-s text-ink-2">{u.lastText}</p>}
                <div className="flex items-center justify-between gap-3">
                  <span className="t-body-s text-ink-2">{u.messages} ta xabar</span>
                  <Link href={`/admin/chatlar/?id=${u.id}`} className="btn btn-secondary btn-sm">
                    <Messages size={15} /> Chatni ochish
                  </Link>
                </div>
              </li>
            ))}
          </ul>
        </>
      )}
      {data && data.total > per && (
        <div className="mt-5 flex items-center justify-center gap-3">
          <button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)} className="btn btn-secondary btn-sm">
            ← Oldingi
          </button>
          <span className="t-body-s text-ink-2">
            {page} / {Math.ceil(data.total / per)}
          </span>
          <button type="button" disabled={page * per >= data.total} onClick={() => setPage(page + 1)} className="btn btn-secondary btn-sm">
            Keyingi →
          </button>
        </div>
      )}
    </>
  );
}
