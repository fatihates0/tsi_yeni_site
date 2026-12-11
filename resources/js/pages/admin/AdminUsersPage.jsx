import React, { useEffect, useState } from 'react';
import AdminLayout from './AdminLayout';
import { api } from '../../lib/api';
import { useApp } from '../../context/AppContext';

export default function AdminUsersPage() {
    const { notify } = useApp();
    const [users, setUsers] = useState([]);

    useEffect(() => {
        api.get('/admin/users').then((res) => setUsers(res.data || []));
    }, []);

    const updateUser = async (id, patch) => {
        try {
            const res = await api.put(`/admin/users/${id}`, patch);
            setUsers((prev) => prev.map((u) => (u.id === id ? res.data : u)));
            notify(res.message);
        } catch (err) {
            notify(err.message, 'error');
        }
    };

    return (
        <AdminLayout
            title="Üyeler & VIP Yönetimi"
            subtitle="Kayıtlı kullanıcıların rollerini ve VIP abonelik paketlerini yönetin"
        >
            <div className="bg-[#161e24] border border-[#2a343c] rounded-[18px] overflow-x-auto">
                <table className="w-full text-left border-collapse">
                    <thead>
                        <tr className="border-b border-[#2a343c] text-[12px] text-[#959ca3]">
                            <th className="py-3.5 px-4 font-semibold">Üye</th>
                            <th className="py-3.5 px-4 font-semibold">E-posta</th>
                            <th className="py-3.5 px-4 font-semibold">Rol</th>
                            <th className="py-3.5 px-4 font-semibold">VIP Paket</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-[#2a343c]/60 text-[13px]">
                        {users.map((u) => (
                            <tr key={u.id} className="hover:bg-[#1f2830]/50">
                                <td className="py-3 px-4">
                                    <div className="flex items-center gap-3">
                                        <img
                                            src={u.avatar_url || '/assets/figma/d504ae5316acbd04.png'}
                                            alt=""
                                            className="size-9 rounded-full object-cover"
                                        />
                                        <span className="font-semibold text-[#f9f8ff]">{u.name}</span>
                                    </div>
                                </td>
                                <td className="py-3 px-4 text-[#959ca3]">{u.email}</td>
                                <td className="py-3 px-4">
                                    <select
                                        value={u.role}
                                        onChange={(e) => updateUser(u.id, { role: e.target.value })}
                                        className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-1.5 text-[12px] text-[#f9f8ff] outline-none cursor-pointer"
                                    >
                                        <option value="user">Üye</option>
                                        <option value="admin">Yönetici</option>
                                    </select>
                                </td>
                                <td className="py-3 px-4">
                                    <select
                                        value={u.vip_plan}
                                        onChange={(e) => updateUser(u.id, { vip_plan: e.target.value })}
                                        className="bg-[#1f2830] border border-[#2a343c] rounded-[10px] px-3 py-1.5 text-[12px] font-semibold text-[#f5c518] outline-none cursor-pointer"
                                    >
                                        <option value="Standart Üye">Standart Üye</option>
                                        <option value="Premium">Premium (VIP Pro)</option>
                                        <option value="VIP Stüdyo">VIP Stüdyo</option>
                                    </select>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </AdminLayout>
    );
}
