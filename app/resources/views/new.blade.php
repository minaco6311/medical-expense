<x-layout title="登録">
    <h1>登録する</h1>
    <p>記録の方法を選んでください。</p>
    <ul class="card-grid">
        <li><a class="action-card" href="{{ route('drafts.index') }}#camera"><strong>撮影する</strong><span>領収書をカメラで撮って読み取ります</span></a></li>
        <li><a class="action-card" href="{{ route('drafts.index') }}#library"><strong>画像を選ぶ</strong><span>保存済みの領収書画像を取り込みます</span></a></li>
        <li><a class="action-card" href="{{ route('expenses.create') }}"><strong>手入力する</strong><span>医療費を入力して記録します</span></a></li>
        <li><a class="action-card" href="{{ route('expenses.create', ['kind' => 'transit']) }}"><strong>交通費を記録する</strong><span>通院の交通費を入力します</span></a></li>
    </ul>
</x-layout>
