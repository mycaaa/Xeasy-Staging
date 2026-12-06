<div class="app-menu navbar-menu">
   <div class="navbar-brand-box">
      {{-- LOGO-NAV-01 (14 Nov 2026): the Xeasy logo opens Dashboard from every page --}}
      <a href="{{ url('/dashboard') }}" class="logo logo-dark" title="Dashboard" aria-label="Xeasy dashboard">
         <span class="logo-sm">
            <img src="{{ asset('custom/xeasy_logo_dark.png') }}" alt="" height="50">
         </span>
         <span class="logo-lg">
            <img src="{{ asset('custom/xeasy_logo_dark.png') }}" alt="" height="50">
         </span>
      </a>
      <a href="{{ url('/dashboard') }}" class="logo logo-light" title="Dashboard" aria-label="Xeasy dashboard">
         <span class="logo-sm">
            <img src="{{ asset('custom/xeasy_logo_ligth.png') }}" alt="" height="50">
         </span>
         <span class="logo-lg">
            <img src="{{ asset('custom/xeasy_logo_ligth.png') }}" alt="" height="50">
         </span>
      </a>
      <button type="button" class="btn btn-sm p-0 fs-20 header-item float-end btn-vertical-sm-hover"
         id="vertical-hover">
         <i class="ri-record-circle-line"></i>
      </button>
   </div>
   {{-- 6 Dec 2026: the theme's demo profile menu (Anna Adame, $ balance, .html links) removed - the top bar has the real one --}}
   <div id="scrollbar">
      <div class="container-fluid">
         <div id="two-column-menu"></div>
         <ul class="navbar-nav" id="navbar-nav">
            <?php
            $menuItems = getMenuTree(auth()->user());
            $menuTree = buildMenuTree($menuItems);
            renderMenuTree($menuTree, $menuItems);
            ?>
         </ul>
      </div>
   </div>
   <div class="sidebar-background"></div>
</div>