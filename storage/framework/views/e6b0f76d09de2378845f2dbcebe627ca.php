<?php $__env->startSection('title', $title); ?>

<?php $__env->startPush('head'); ?>
    <link rel="stylesheet" href="/marketplace-assets/guest.css?v=<?php echo e($assetVersion); ?>">
    <script src="/marketplace-assets/guest.js?v=<?php echo e($assetVersion); ?>" defer></script>
<?php $__env->stopPush(); ?>

<?php $__env->startSection('content'); ?>
<main id="main" class="co" tabindex="-1">
    <div class="wrap co-grid">
        <section class="co-event" aria-labelledby="co-event-title">
            <?php echo $__env->make('marketplace.partials.poster', ['t' => $event + ['state' => $over ? 'sold_out' : 'on_sale']], array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
            <div class="co-event-body">
                <p class="card-when"><time datetime="<?php echo e($event['datetime']); ?>"><?php echo e($event['date_text']); ?>, <?php echo e($event['time_text']); ?></time></p>
                <h1 class="co-title" id="co-event-title"><?php echo e($event['title']); ?></h1>
                <?php if($event['venue'] !== ''): ?>
                    <p class="card-venue"><?php echo e($event['venue']); ?></p>
                <?php endif; ?>
            </div>
        </section>

        <div class="co-side">
            <?php if(! $can_buy): ?>
                <section class="co-panel" data-co-closed>
                    <?php if($over): ?>
                        <h2>এই ইভেন্ট শেষ হয়ে গেছে</h2>
                        <p class="co-lede">এই ইভেন্টের টিকিট বিক্রি বন্ধ।</p>
                    <?php elseif($no_payment): ?>
                        <h2>এখন অনলাইনে কেনা যাচ্ছে না</h2>
                        <p class="co-lede">এই ইভেন্টের অনলাইন পেমেন্ট এখনো চালু হয়নি। একটু পরে আবার দেখুন, অথবা আয়োজকের সঙ্গে যোগাযোগ করুন।</p>
                    <?php else: ?>
                        <h2>এখন কেনার মতো টিকিট নেই</h2>
                        <p class="co-lede">সব টিকিট শেষ, অথবা বিক্রি এখনো শুরু হয়নি। নিচে প্রতিটি টিকিটের অবস্থা দেখুন।</p>
                    <?php endif; ?>
                    <?php if(count($types) > 0): ?>
                        <ul class="co-types">
                            <?php $__currentLoopData = $types; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $type): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                <li class="co-type">
                                    <div class="co-type-info">
                                        <p class="co-type-name"><?php echo e($type['name']); ?></p>
                                        <p class="price"><?php echo e($type['price_text']); ?></p>
                                    </div>
                                    <p class="badge badge--<?php echo e($type['state']); ?>"><?php echo e($type['state_label']); ?></p>
                                </li>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        </ul>
                    <?php endif; ?>
                    <p><a class="btn btn--quiet" href="/#events">অন্য ইভেন্ট দেখুন</a></p>
                </section>
            <?php else: ?>
                <form class="co-panel" id="co-form" novalidate
                      data-api="<?php echo e($apiBase); ?>" data-lookup="<?php echo e($lookupUrl); ?>"
                      data-can-pay="<?php echo e($can_pay ? '1' : '0'); ?>">
                    <h2>টিকিট বেছে নিন</h2>
                    <ul class="co-types">
                        <?php $__currentLoopData = $types; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $type): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                            <li class="co-type<?php echo e($type['pickable'] ? '' : ' co-type--off'); ?>"
                                <?php if($type['pickable']): ?> data-type="<?php echo e($type['id']); ?>" data-price="<?php echo e($type['price_minor']); ?>" data-max="<?php echo e($type['max']); ?>" <?php endif; ?>>
                                <div class="co-type-info">
                                    <p class="co-type-name"><?php echo e($type['name']); ?></p>
                                    <p class="price"><?php echo e($type['price_text']); ?></p>
                                    <?php if(! $type['buyable']): ?>
                                        <p class="badge badge--<?php echo e($type['state']); ?>"><?php echo e($type['state_label']); ?></p>
                                    <?php elseif(! $type['pickable']): ?>
                                        <p class="co-hint">এই টিকিটের অনলাইন পেমেন্ট এখন চালু নেই।</p>
                                    <?php else: ?>
                                        <p class="co-hint">এক অর্ডারে সর্বোচ্চ <?php echo e(\App\Modules\Marketplace\Support\Bangla::count($type['max'])); ?></p>
                                    <?php endif; ?>
                                </div>
                                <?php if($type['pickable']): ?>
                                    <div class="co-qty">
                                        <button class="co-step" type="button" data-step="-1" aria-label="<?php echo e($type['name']); ?>: একটি কমান">−</button>
                                        <input class="co-count" type="number" inputmode="numeric" min="0" max="<?php echo e($type['max']); ?>" step="1" value="0"
                                               aria-label="<?php echo e($type['name']); ?>: টিকিটের সংখ্যা">
                                        <button class="co-step" type="button" data-step="1" aria-label="<?php echo e($type['name']); ?>: একটি বাড়ান">+</button>
                                    </div>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                    </ul>

                    <p class="co-total">মোট <strong id="co-total" aria-live="polite">৳০</strong></p>

                    <?php if(count($gateways) > 1): ?>
                        <fieldset class="co-pay" id="co-gateways">
                            <legend>পেমেন্টের মাধ্যম</legend>
                            <?php $__currentLoopData = $gateways; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $gi => $gateway): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                                <label class="co-choice">
                                    <input type="radio" name="gateway" value="<?php echo e($gateway['key']); ?>" <?php if($gi === 0): echo 'checked'; endif; ?>>
                                    <span><?php echo e($gateway['name']); ?></span>
                                </label>
                            <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                        </fieldset>
                    <?php elseif(count($gateways) === 1): ?>
                        <input type="hidden" name="gateway" value="<?php echo e($gateways[0]['key']); ?>">
                    <?php endif; ?>

                    <h2>আপনার তথ্য</h2>
                    <p class="co-lede">অ্যাকাউন্ট খোলা লাগবে না। টিকিট আর QR কোড এই ইমেইলে যাবে, তাই ঠিকানাটা মিলিয়ে নিন।</p>
                    <label class="co-field">নাম
                        <input id="co-name" name="name" type="text" autocomplete="name" maxlength="100" required>
                        <span class="co-error" data-error="buyer.name" hidden></span>
                    </label>
                    <label class="co-field">মোবাইল নম্বর
                        <input id="co-phone" name="phone" type="tel" inputmode="tel" autocomplete="tel" maxlength="20" placeholder="01712345678" required>
                        <span class="co-error" data-error="buyer.phone" hidden></span>
                    </label>
                    <label class="co-field">ইমেইল
                        <input id="co-email" name="email" type="email" inputmode="email" autocomplete="email" maxlength="255" placeholder="you@example.com" required>
                        <span class="co-error" data-error="buyer.email" hidden></span>
                    </label>

                    <p class="co-alert" id="co-alert" role="alert" hidden></p>
                    <button class="btn btn--primary co-submit" id="co-submit" type="submit" disabled>টিকিট কিনুন</button>
                    <noscript><p class="co-alert">টিকিট কিনতে এই পাতায় JavaScript চালু থাকা দরকার।</p></noscript>
                    <p class="co-note">আগে কিনেছেন? <a href="<?php echo e($lookupUrl); ?>">অর্ডার কোড আর ইমেইল দিয়ে টিকিট খুঁজুন</a>।</p>
                </form>

                <section class="co-panel" id="co-done" tabindex="-1" hidden>
                    <h2 id="co-done-title"></h2>
                    <p class="co-lede" id="co-done-text"></p>
                    <p class="co-code">অর্ডার কোড <strong id="co-done-code"></strong></p>
                    <p class="co-note">এই কোডটা লিখে রাখুন। ইমেইল না পেলে কোড আর ইমেইল ঠিকানা দিয়ে টিকিট আবার বের করা যাবে।</p>
                    <ul class="co-tickets" id="co-done-tickets" hidden></ul>
                    <p class="co-actions">
                        <a class="btn btn--primary" id="co-done-pay" href="#" hidden>এখনই পেমেন্টে যান</a>
                        <a class="btn btn--quiet" id="co-done-lookup" href="<?php echo e($lookupUrl); ?>">টিকিট খুঁজুন</a>
                    </p>
                </section>
            <?php endif; ?>
        </div>
    </div>
</main>
<?php $__env->stopSection(); ?>

<?php echo $__env->make('marketplace.layout', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?><?php /**PATH /home/hatch/workspace/merge-chain/p2-eventpage-r18-verify5/resources/views/marketplace/checkout.blade.php ENDPATH**/ ?>