"use client";

import AuthGate from "../AuthGate";
import AccountScreen from "./AccountScreen";

export default function AccountPage() {
  return <AuthGate>{({ token, logout }) => <AccountScreen token={token} onLoggedOut={logout} />}</AuthGate>;
}
