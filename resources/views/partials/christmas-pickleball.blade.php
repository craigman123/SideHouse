@php
    // Two snowmen facing each other across the net.
    // x = feet position in the SVG, flip = -1 mirrors the right one so it faces left.
    $pbPlayers = [
        ['side' => 'left',  'x' => 70,  'flip' => 1,  'scarf' => '#e0323f', 'paddle' => '#2f8cff', 'hat' => 'santa'],
        ['side' => 'right', 'x' => 270, 'flip' => -1, 'scarf' => '#21b866', 'paddle' => '#ff5a4f', 'hat' => 'beanie'],
    ];
@endphp

<div class="christmas-pickleball" aria-hidden="true" data-pickleball>
    <svg viewBox="0 0 340 160" xmlns="http://www.w3.org/2000/svg" focusable="false">
        {{-- Net --}}
        <g class="pb-net">
            <line class="pb-net-post" x1="170" y1="122" x2="170" y2="156"/>
            <rect class="pb-net-mesh" x="158" y="123" width="24" height="26" rx="1"/>
            <line class="pb-net-line" x1="158" y1="129" x2="182" y2="129"/>
            <line class="pb-net-line" x1="158" y1="135" x2="182" y2="135"/>
            <line class="pb-net-line" x1="158" y1="141" x2="182" y2="141"/>
            <line class="pb-net-line" x1="164" y1="123" x2="164" y2="149"/>
            <line class="pb-net-line" x1="170" y1="123" x2="170" y2="149"/>
            <line class="pb-net-line" x1="176" y1="123" x2="176" y2="149"/>
            <rect class="pb-net-top" x="157" y="121" width="26" height="3" rx="1.5"/>
        </g>

        <ellipse class="pb-ball-shadow" cx="106" cy="155" rx="5" ry="1.5"/>

        @foreach ($pbPlayers as $p)
            <g class="pb-player pb-player--{{ $p['side'] }}"
               transform="translate({{ $p['x'] }} 156) scale({{ $p['flip'] }} 1)">
                <ellipse class="pb-ground-shadow" cx="0" cy="0" rx="26" ry="4"/>

                <g class="pb-body">
                    {{-- Back arm (stick) --}}
                    <path class="pb-stick" d="M-13 -50 L-30 -60 M-24 -56 L-28 -64"/>

                    {{-- Body --}}
                    <circle class="pb-snow" cx="0" cy="-20" r="22"/>
                    <circle class="pb-snow" cx="0" cy="-52" r="16"/>
                    <circle class="pb-snow" cx="0" cy="-78" r="12"/>

                    {{-- Buttons --}}
                    <circle class="pb-coal" cx="1" cy="-44" r="1.7"/>
                    <circle class="pb-coal" cx="1" cy="-36" r="1.7"/>
                    <circle class="pb-coal" cx="1" cy="-28" r="1.7"/>

                    {{-- Face --}}
                    <circle class="pb-coal" cx="3" cy="-81" r="1.4"/>
                    <circle class="pb-coal" cx="9" cy="-81" r="1.4"/>
                    <path class="pb-nose" d="M8 -77 L20 -75 L8 -73 Z"/>
                    <path class="pb-smile" d="M2 -72 Q6 -69 10 -72"/>

                    {{-- Scarf --}}
                    <rect x="-13" y="-68" width="26" height="6" rx="3" fill="{{ $p['scarf'] }}"/>
                    <rect x="-9" y="-64" width="6" height="14" rx="2" fill="{{ $p['scarf'] }}"/>

                    {{-- Hat --}}
                    @if ($p['hat'] === 'santa')
                        <path d="M-12 -85 Q-6 -108 12 -106 Q16 -97 12 -85 Z" fill="#d6283a"/>
                        <rect x="-14" y="-88" width="28" height="6" rx="3" fill="#fff"/>
                        <circle cx="12" cy="-106" r="3.6" fill="#fff"/>
                    @else
                        <path d="M-12 -85 Q-12 -104 0 -104 Q12 -104 12 -85 Z" fill="#1fa35c"/>
                        <rect x="-13" y="-88" width="26" height="6" rx="2" fill="#0f7a42"/>
                        <circle cx="0" cy="-106" r="3.4" fill="#fff"/>
                    @endif

                    {{-- Front arm + paddle (rotated by JS/CSS around the shoulder) --}}
                    <g transform="translate(8 -48)">
                        <g class="pb-arm">
                            <line class="pb-arm-stick" x1="0" y1="0" x2="22" y2="0"/>
                            <g transform="translate(22 0)">
                                <rect x="0" y="-9" width="13" height="18" rx="4" fill="{{ $p['paddle'] }}" stroke="rgba(0,0,0,.25)" stroke-width=".8"/>
                                <circle cx="4.5" cy="-3" r="1" fill="rgba(255,255,255,.55)"/>
                                <circle cx="8.5" cy="-3" r="1" fill="rgba(255,255,255,.55)"/>
                                <circle cx="4.5" cy="3"  r="1" fill="rgba(255,255,255,.55)"/>
                                <circle cx="8.5" cy="3"  r="1" fill="rgba(255,255,255,.55)"/>
                            </g>
                        </g>
                    </g>
                </g>
            </g>
        @endforeach

        {{-- Ball (moved by christmas-pickleball.js) --}}
        <g class="pb-ball" transform="translate(106 112)">
            <circle r="4.6" fill="#f3e24a" stroke="#c4b22a" stroke-width=".8"/>
            <circle cx="-1.5" cy="-1.3" r=".9" fill="#c4b22a"/>
            <circle cx="1.8"  cy="-.8"  r=".9" fill="#c4b22a"/>
            <circle cx="-.2"  cy="1.8"  r=".9" fill="#c4b22a"/>
        </g>
    </svg>
</div>