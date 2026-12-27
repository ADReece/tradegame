<!-- The game's icon set. Rendered once in App.vue; <Icon name="..."> references it. -->
<template>
  <svg width="0" height="0" style="position:absolute" aria-hidden="true">
    <defs>
      <symbol id="i-hp" viewBox="0 0 24 24"><path fill="currentColor" d="M12 21s-7.5-4.6-9.6-9.2C.9 8.4 3.2 4.5 7 4.5c2 0 3.4 1 5 2.8 1.6-1.8 3-2.8 5-2.8 3.8 0 6.1 3.9 4.6 7.3C19.5 16.4 12 21 12 21z"/></symbol>
      <symbol id="i-energy" viewBox="0 0 24 24"><path fill="currentColor" d="M13 2 4 14h6l-1 8 9-12h-6z"/></symbol>
      <symbol id="i-atk" viewBox="0 0 24 24"><path fill="currentColor" d="M3 20.5 4.5 22l3-3 2 2 1.5-1.5-2-2L19.5 7 21 3l-4 1.5L6.5 15l-2-2L3 14.5l2 2z"/></symbol>
      <symbol id="i-def" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2 4 5v6c0 5.2 3.4 9.6 8 11 4.6-1.4 8-5.8 8-11V5z"/></symbol>
      <symbol id="i-silver" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="#b8c0cc"/><circle cx="12" cy="12" r="5.5" fill="none" stroke="#6f7a88" stroke-width="1.5"/></symbol>
      <symbol id="i-gold" viewBox="0 0 24 24"><circle cx="12" cy="12" r="9" fill="#f4c542"/><circle cx="12" cy="12" r="5.5" fill="none" stroke="#b8860b" stroke-width="1.5"/></symbol>
      <symbol id="i-dust" viewBox="0 0 24 24"><path fill="currentColor" d="m12 2 2.2 6.3L21 10l-5.5 4.2L17.5 22 12 18.2 6.5 22l2-7.8L3 10l6.8-1.7z"/></symbol>
      <symbol id="i-xp" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2 2 12l10 10 10-10zm0 5 5 5-5 5-5-5z"/></symbol>
      <symbol id="i-home" viewBox="0 0 24 24"><path fill="currentColor" d="M12 3 2 12h3v9h5v-6h4v6h5v-9h3z"/></symbol>
      <symbol id="i-sword" viewBox="0 0 24 24"><path fill="currentColor" d="M3 20.5 4.5 22l3-3 2 2 1.5-1.5-2-2L19.5 7 21 3l-4 1.5L6.5 15l-2-2L3 14.5l2 2z"/></symbol>
      <symbol id="i-shield" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2 4 5v6c0 5.2 3.4 9.6 8 11 4.6-1.4 8-5.8 8-11V5zm0 3.2 5.5 2v3.8c0 3.6-2.2 6.9-5.5 8.2-3.3-1.3-5.5-4.6-5.5-8.2V7.2z"/></symbol>
      <symbol id="i-armour" viewBox="0 0 24 24"><path fill="currentColor" d="M8 3h8l2 4v5l-2 2v7H8v-7l-2-2V7zm2 3-1 2 3 1 3-1-1-2z"/></symbol>
      <symbol id="i-pet" viewBox="0 0 24 24"><path fill="currentColor" d="M5 4c1.5 0 2.5 1.3 3 3l-.2 2C6.3 9 5 7 5 4zm14 0c0 3-1.3 5-2.8 5L16 7c.5-1.7 1.5-3 3-3zM12 8c3.3 0 6 2.7 6 6 0 2.7-1.4 5-3.5 6.1L12 18l-2.5 2.1C7.4 19 6 16.7 6 14c0-3.3 2.7-6 6-6z"/></symbol>
      <symbol id="i-potion" viewBox="0 0 24 24"><path fill="currentColor" d="M9 2h6v2h-1v4.3l4.5 7.5A3 3 0 0 1 16 20H8a3 3 0 0 1-2.5-4.2L10 8.3V4H9zm1.7 8L8 15h8l-2.7-5z"/></symbol>
      <symbol id="i-herb" viewBox="0 0 24 24"><path fill="currentColor" d="M20 3c-7 0-12 3.5-13.5 9.2-.6 2.3-.5 4.4 0 6.1L4 20.8 5.2 22l2.5-2.5c1.7.5 3.8.6 6.1 0C19.5 18 21 12 20 3zM9.1 17.4l6.2-6.2-1.4-1.4-6 6c-.1-1.1 0-2.2.3-3.2C9.4 8.2 13 5.6 18 5.1c.5 6.3-2 10.3-6.7 11.6-.8.2-1.5.3-2.2.7z"/></symbol>
      <symbol id="i-compass" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 2a8 8 0 1 1 0 16 8 8 0 0 1 0-16zm4.5 3.5-6.2 2.8-2.8 6.2 6.2-2.8zM12 10.8a1.2 1.2 0 1 1 0 2.4 1.2 1.2 0 0 1 0-2.4z"/></symbol>
      <symbol id="i-trinket" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2 4 8l8 14 8-14zm0 3.5L16.8 9H7.2zM7.4 11h9.2L12 18.5z"/></symbol>
      <symbol id="i-crate" viewBox="0 0 24 24"><path fill="currentColor" d="M3 7l9-4 9 4v10l-9 4-9-4zm9 2.2L17.5 7 12 4.6 6.5 7zM5 9.2v6.5l6 2.7v-6.5zm14 0-6 2.7v6.5l6-2.7z"/></symbol>
      <symbol id="i-key" viewBox="0 0 24 24"><path fill="currentColor" d="M7 2a5 5 0 1 0 4.6 7L13 10.4V13h2v2h2v2h3v-3.6L12.6 7.4A5 5 0 0 0 7 2zm0 3a2 2 0 1 1 0 4 2 2 0 0 1 0-4z"/></symbol>
      <symbol id="i-user" viewBox="0 0 24 24"><path fill="currentColor" d="M12 12a5 5 0 1 0 0-10 5 5 0 0 0 0 10zm0 2c-5 0-9 2.5-9 5.5V22h18v-2.5c0-3-4-5.5-9-5.5z"/></symbol>
      <symbol id="i-bag" viewBox="0 0 24 24"><path fill="currentColor" d="M8 7V6a4 4 0 0 1 8 0v1h3l1 15H4L5 7zm2 0h4V6a2 2 0 0 0-4 0z"/></symbol>
      <symbol id="i-gavel" viewBox="0 0 24 24"><path fill="currentColor" d="m14 3 7 7-2 2-7-7zm-3 3 7 7-7 7-2-2 5-5-5-5zM2 20h10v2H2z"/></symbol>
      <symbol id="i-skull" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2a8 8 0 0 0-8 8c0 3 1.6 5.4 4 6.7V20h8v-3.3c2.4-1.3 4-3.7 4-6.7a8 8 0 0 0-8-8zM9 9a2 2 0 1 1 0 4 2 2 0 0 1 0-4zm6 0a2 2 0 1 1 0 4 2 2 0 0 1 0-4zm-3 5 1 2h-2z"/></symbol>
      <symbol id="i-boss" viewBox="0 0 24 24"><path fill="currentColor" d="M4 3 7 8l5-3 5 3 3-5v13a4 4 0 0 1-4 4H8a4 4 0 0 1-4-4zm5 8a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3zm6 0a1.5 1.5 0 1 0 0 3 1.5 1.5 0 0 0 0-3z"/></symbol>
      <symbol id="i-book" viewBox="0 0 24 24"><path fill="currentColor" d="M4 3h7a3 3 0 0 1 3 3v15a2 2 0 0 0-2-2H4zm16 0h-7a3 3 0 0 0-3 3v15a2 2 0 0 1 2-2h8z"/></symbol>
      <symbol id="i-bell" viewBox="0 0 24 24"><path fill="currentColor" d="M12 2a1.5 1.5 0 0 1 1.5 1.5v.7A6.5 6.5 0 0 1 18.5 10.5V15l2 2.5V19h-17v-1.5l2-2.5v-4.5a6.5 6.5 0 0 1 5-6.3v-.7A1.5 1.5 0 0 1 12 2zm-2.5 18h5a2.5 2.5 0 0 1-5 0z"/></symbol>
      <symbol id="i-menu" viewBox="0 0 24 24"><path fill="currentColor" d="M3 6h18v2H3zm0 5h18v2H3zm0 5h18v2H3z"/></symbol>
      <symbol id="i-chat" viewBox="0 0 24 24"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2zm3 6a1.3 1.3 0 1 0 0 2.6A1.3 1.3 0 0 0 7 10zm5 0a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6zm5 0a1.3 1.3 0 1 0 0 2.6 1.3 1.3 0 0 0 0-2.6z"/></symbol>
      <symbol id="i-rating" viewBox="0 0 24 24"><path fill="currentColor" d="M5 20h14v2H5zm7-18 2.9 6.3L22 9l-5 4.6 1.4 6.9L12 17l-6.4 3.5L7 13.6 2 9l7.1-.7z"/></symbol>
      <symbol id="i-search" viewBox="0 0 24 24"><path fill="currentColor" d="M10 3a7 7 0 0 1 5.6 11.2l5.6 5.6-1.4 1.4-5.6-5.6A7 7 0 1 1 10 3zm0 2a5 5 0 1 0 0 10 5 5 0 0 0 0-10z"/></symbol>
    </defs>
  </svg>
</template>
