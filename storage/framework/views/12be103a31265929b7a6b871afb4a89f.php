
<?php
    $t = $theme;
    $layout = $t['layout']; // stub | banner
    $g = $t['class_gradient'] ?? null;
    $grad = $g ? $g['css'] : $t['primary'];
    $onGrad = $g ? $g['on_gradient'] : $t['on_primary'];
    $pageBg = $t['page_bg']; $pageFg = $t['text_color_resolved'] ?? $t['page_fg'];
    $darkPage = $t['page'] === 'dark';
    $gridDark = $t['grid'] === 'dark';
    $termsDark = $t['terms'] === 'dark';
    // Detail-grid cards: light = white card + dark text; dark = theme-coloured card + light text.
    $gridBg = $gridDark ? $t['primary'] : '#FFFFFF';
    $gridFg = $gridDark ? $t['on_primary'] : '#111827';
    $gridMuted = $gridDark ? $t['on_primary'] : '#4B5563';
    $gridBorder = $gridDark ? $t['accent'] : '#E5E7EB';
    // Terms panel: dark = theme-coloured panel; light = white panel.
    $termsBg = $termsDark ? $t['primary'] : '#FFFFFF';
    $termsFg = $termsDark ? $t['on_primary'] : '#111827';
    $termsMuted = $termsDark ? $t['on_primary'] : '#4B5563';
    $termsBorder = $termsDark ? $t['accent'] : '#E5E7EB';
    $titleStyle = $t['title'] === 'sans-bold'
        ? "font-family:Arial,Helvetica,sans-serif;font-weight:900;"
        : "font-family:Georgia,'Times New Roman',serif;font-style:italic;font-weight:bold;";
    $pillStyle = $t['pill'] === 'solid'
        ? "background:{$t['primary']};color:{$t['on_primary']};"
        : "background:transparent;color:" . ($darkPage ? $t['accent'] : $t['primary']) . ";border:2px solid " . ($darkPage ? $t['accent'] : $t['primary']) . ";";
    $classLabel = strtoupper($t['class'] ?? $ticket['ticket_type']);
    $holderLine = $ticket['holder'] . (!empty($ticket['phone']) ? ' · ' . $ticket['phone'] : '');
    // FINAL A4 TICKET SPEC (owner 2026-11-28 ~09:10 +06, authoritative): layer 1 is the full-page
    // background image — it covers the ENTIRE page, never a narrow container in the middle, never
    // covered by a solid panel. The ticket table spans the usable width (~190 mm on A4: 210 mm
    // minus 10 mm margins each side ≈ 720 px). Layer 2 is the glass veil: a translucent white
    // fill at the chosen opacity (never backdrop-filter — the PDF renderer cannot do it). When a
    // background is set the header cell and the stub cell go transparent — the header artwork
    // (layer 3) sits on the background, it does not hide it behind a purple panel. Without a
    // background the solid theme look is unchanged (fallback).
    $hasBg = !empty($background);
    $glassOpacity = max(0, min(100, (int) ($t['glass_opacity'] ?? 12)));
    $glass = number_format($glassOpacity / 100, 2);
    $bgFit = $t['background_fit'] ?? 'cover';
    $bgPos = $t['background_position'] ?? 'center';
    $headerPos = $t['header_position'] ?? 'center';
    $bodyBg = $hasBg ? 'url("' . $background . '") ' . $bgPos . ' / ' . ($bgFit === 'contain' ? 'contain' : 'cover') . ' no-repeat' : $pageBg;
    $headerBg = $hasBg ? 'transparent' : $grad;
    $stubBg = $hasBg ? 'transparent' : $t['page_bg'];
    $glassStyle = $hasBg ? "background:rgba(255,255,255,{$glass});" : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?php echo e($ticket['event_title']); ?> · <?php echo e($ticket['code']); ?></title>

<style>
@page { size: <?php echo e($t['page_size'] ?? 'A4'); ?>; margin: 0 10mm; }

@media print {
  body { padding: 0 !important; }
  tr { page-break-inside: avoid; }
}
</style>
</head>
<body style="margin:0;padding:0;background:<?php echo e($bodyBg); ?>;background-color:<?php echo e($pageBg); ?>;font-family:Arial,Helvetica,sans-serif;color:<?php echo e($pageFg); ?>;">
<table role="presentation" data-theme="<?php echo e($t['key']); ?>" data-layout="<?php echo e($layout); ?>" data-class="<?php echo e($t['class'] ?? $ticket['ticket_type']); ?>" cellpadding="0" cellspacing="0" width="100%" style="max-width:720px;margin:0 auto;border-collapse:separate;<?php echo e($glassStyle); ?>">
    
    <?php if($layout === 'stub'): ?>
    <tr>
        <td style="padding:0;border:1px solid <?php echo e($t['accent']); ?>;border-radius:12px 0 0 12px;background:<?php echo e($headerBg); ?>;color:<?php echo e($onGrad); ?>;">
            <?php if($banner): ?>
            <img src="<?php echo e($banner); ?>" alt="" width="480" style="display:block;width:100%;max-height:180px;object-fit:cover;object-position:<?php echo e($headerPos); ?>;border:0;border-radius:12px 0 0 0;">
            <?php endif; ?>
            <div style="padding:14px 20px;">
                <div style="<?php echo e($titleStyle); ?>font-size:30px;line-height:1.15;"><?php echo e($ticket['event_title']); ?></div>
                <div style="font-size:13px;letter-spacing:2px;text-transform:uppercase;margin-top:8px;opacity:0.9;"><?php echo e($ticket['starts_at']); ?></div>
            </div>
        </td>
        <td width="118" valign="top" style="width:118px;padding:0;border:1px solid <?php echo e($t['accent']); ?>;border-left:3px dashed <?php echo e($t['accent']); ?>;border-radius:0 12px 12px 0;background:<?php echo e($stubBg); ?>;color:<?php echo e($pageFg); ?>;">
            <table role="presentation" cellpadding="0" cellspacing="0" width="100%">
                <tr><td style="padding:10px 8px 0;text-align:center;">
                    <?php if($qr): ?>
                    <span style="display:inline-block;background:#FFFFFF;padding:4px;border:1px solid #E5E7EB;"><?php echo str_replace('width="240" height="240"', 'width="72" height="72"', $qr['markup']); ?></span>
                    <?php endif; ?>
                    <div style="font-size:10px;letter-spacing:1px;margin-top:6px;">TICKET NO.</div>
                    <div style="font-size:11px;font-weight:bold;font-family:'Courier New',monospace;"><?php echo e($ticket['code']); ?></div>
                </td></tr>
                <tr><td style="padding:8px 0 10px;background:<?php echo e($t['strip_css']); ?>;color:<?php echo e($t['strip_fg']); ?>;text-align:center;">
                    <div style="writing-mode:vertical-rl;font-size:16px;font-weight:bold;letter-spacing:4px;margin:0 auto;">ADMIT ONE</div>
                </td></tr>
            </table>
        </td>
    </tr>
    <?php else: ?>
    <tr><td style="padding:0;border:1px solid <?php echo e($t['accent']); ?>;border-radius:12px;background:<?php echo e($headerBg); ?>;color:<?php echo e($onGrad); ?>;">
        <?php if($banner): ?>
        <img src="<?php echo e($banner); ?>" alt="" width="640" style="display:block;width:100%;max-height:180px;object-fit:cover;object-position:<?php echo e($headerPos); ?>;border:0;border-radius:12px 12px 0 0;">
        <?php endif; ?>
        <div style="padding:16px 20px;text-align:center;">
            <div style="<?php echo e($titleStyle); ?>font-size:32px;line-height:1.15;"><?php echo e($ticket['event_title']); ?></div>
            <div style="font-size:13px;letter-spacing:2px;text-transform:uppercase;margin-top:8px;opacity:0.9;"><?php echo e($ticket['starts_at']); ?></div>
        </div>
    </td></tr>
    <?php endif; ?>
    
    <tr><td colspan="2" style="padding:10px 0 2px;text-align:center;">
        <span style="display:inline-block;padding:8px 22px;border-radius:999px;font-size:14px;font-weight:bold;letter-spacing:1px;<?php echo e($pillStyle); ?>"><?php echo e($classLabel); ?> - ENTRY PASS</span>
    </td></tr>
    
    <tr><td colspan="2" style="padding:10px 0 0;">
        <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border:1px solid <?php echo e($gridBorder); ?>;border-radius:10px;border-collapse:separate;overflow:hidden;background:<?php echo e($gridBg); ?>;color:<?php echo e($gridFg); ?>;">
            <tr>
                <td width="50%" style="padding:10px 14px;border-bottom:1px solid <?php echo e($gridBorder); ?>;border-right:1px solid <?php echo e($gridBorder); ?>;"><div style="font-size:11px;letter-spacing:1px;color:<?php echo e($gridMuted); ?>;">TICKET ID</div><div style="font-size:16px;font-weight:bold;font-family:'Courier New',monospace;"><?php echo e($ticket['code']); ?></div></td>
                <td width="50%" style="padding:10px 14px;border-bottom:1px solid <?php echo e($gridBorder); ?>;"><div style="font-size:11px;letter-spacing:1px;color:<?php echo e($gridMuted); ?>;">DATE &amp; VENUE</div><div style="font-size:16px;font-weight:bold;"><?php echo e($ticket['starts_at']); ?></div></td>
            </tr>
            <tr>
                <td style="padding:10px 14px;border-bottom:1px solid <?php echo e($gridBorder); ?>;border-right:1px solid <?php echo e($gridBorder); ?>;"><div style="font-size:11px;letter-spacing:1px;color:<?php echo e($gridMuted); ?>;">ORDER ID</div><div style="font-size:16px;font-weight:bold;font-family:'Courier New',monospace;"><?php echo e($ticket['order_code']); ?></div></td>
                <td style="padding:10px 14px;border-bottom:1px solid <?php echo e($gridBorder); ?>;"><div style="font-size:11px;letter-spacing:1px;color:<?php echo e($gridMuted); ?>;">VENUE</div><div style="font-size:16px;font-weight:bold;"><?php echo e($ticket['venue'] ?: '—'); ?></div></td>
            </tr>
            <tr>
                <td style="padding:10px 14px;border-right:1px solid <?php echo e($gridBorder); ?>;"><div style="font-size:11px;letter-spacing:1px;color:<?php echo e($gridMuted); ?>;">NAME</div><div style="font-size:16px;font-weight:bold;"><?php echo e($holderLine); ?></div></td>
                <td style="padding:10px 14px;"><div style="font-size:11px;letter-spacing:1px;color:<?php echo e($gridMuted); ?>;">PRICE</div><div style="font-size:16px;font-weight:bold;"><?php echo e($ticket['price']); ?></div></td>
            </tr>
        </table>
    </td></tr>
    <?php if($ticket['notice']): ?>
    <tr><td colspan="2" style="padding:10px 0 0;"><div style="padding:10px 12px;background:#FEF3C7;color:#78350F;border-radius:6px;font-weight:bold;"><?php echo e($ticket['notice']); ?></div></td></tr>
    <?php endif; ?>
    <tr><td colspan="2" style="padding:10px 0 0;font-size:12px;color:<?php echo e($pageFg); ?>;">The entry pass is not transferable and not for sale. The organizers are not liable in any way for any unauthorized and unethical purchase/sale or transfer of the pass by a third party.</td></tr>
    
    <tr><td colspan="2" style="padding:10px 0 0;">
        <table role="presentation" cellpadding="0" cellspacing="0" width="100%" style="border:1px solid <?php echo e($termsBorder); ?>;border-radius:10px;border-collapse:separate;overflow:hidden;background:<?php echo e($termsBg); ?>;color:<?php echo e($termsFg); ?>;">
            <tr>
                <td valign="top" style="padding:12px;">
                    <div style="font-size:16px;font-weight:bold;color:<?php echo e($t['accent']); ?>;margin-bottom:8px;">Terms &amp; Conditions</div>
                    <ul style="margin:0;padding-left:18px;font-size:13px;line-height:1.55;color:<?php echo e($termsFg); ?>;">
                        <li>One ticket admits one person only.</li>
                        <li>Age limit: 16+. Valid ticket and photo ID required.</li>
                        <li>Tickets are non-transferable, non-refundable &amp; non-resalable.</li>
                        <li>Weapons, alcohol, drugs, tobacco/vapes, outside food &amp; drinks are prohibited.</li>
                        <li>Bags, power banks, chargers &amp; Bluetooth speakers are not allowed.</li>
                        <li>Security checks may be conducted at entry.</li>
                        <li>No refund unless the event is cancelled.</li>
                        <li>Management reserves the right to refuse entry or remove anyone causing disturbance or posing a security risk.</li>
                        <li>CCTV, photography and videography will be in operation at the venue.</li>
                        <li>Tickabo is responsible only for ticketing services. All event-related matters, including event management and decisions, are the responsibility of the Event Management Company.</li>
                    </ul>
                </td>
                <?php if($qr): ?>
                <td width="180" valign="top" style="width:180px;padding:16px;text-align:center;border-left:1px solid <?php echo e($termsBorder); ?>;">
                    <span style="display:inline-block;background:#FFFFFF;padding:6px;border:1px solid #E5E7EB;"><?php echo str_replace('width="240" height="240"', 'width="140" height="140"', $qr['markup']); ?></span>
                    <div style="font-size:12px;color:<?php echo e($termsMuted); ?>;margin-top:8px;">Show this QR at the gate. Do not share it.</div>
                </td>
                <?php endif; ?>
            </tr>
        </table>
    </td></tr>
    
    <tr><td colspan="2" style="padding:10px 0 0;">
        <div style="padding:10px 14px;border-radius:8px;background:<?php echo e($grad); ?>;color:<?php echo e($onGrad); ?>;text-align:center;font-size:15px;font-weight:bold;"><?php echo e($ticket['event_title']); ?> &nbsp;|&nbsp; <?php echo e($ticket['starts_at']); ?></div>
        <div style="text-align:center;font-size:14px;margin-top:12px;color:<?php echo e($pageFg); ?>;">Ticketing Partner: <b>Tickabo</b></div>
        <div style="text-align:center;font-size:11px;margin-top:8px;color:<?php echo e($pageFg); ?>;opacity:0.75;"><?php echo e($t['name']); ?> theme · <?php echo e($ticket['event_code']); ?> · Valid once. Screenshots work, but whoever shows it first gets in.</div>
    </td></tr>
</table>
</body>
</html>
<?php /**PATH /home/hatch/workspace/merge-chain/mm-picker-verify/resources/views/tickets/themed.blade.php ENDPATH**/ ?>