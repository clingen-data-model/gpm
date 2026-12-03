<?php

namespace App\Actions;

use App\Events\CommentDeleted;
use App\Models\Comment;
use Lorisleiva\Actions\ActionRequest;
use Lorisleiva\Actions\Concerns\AsController;

class CommentDelete
{
    	use AsController;

    public function handle(Comment $comment)
    {
        $cmt = $comment;
        $comment->delete();
        event(new CommentDeleted($cmt));
    }

    public function asController(ActionRequest $request, Comment $comment)
    {
        return $this->handle($comment);
    }

    public function authorize(ActionRequest $request):bool
    {
        $comment = $request->route('comment');
        return $comment->isOwnedBy($request->user()->person) || $request->user()->hasPermissionTo('comments-manage');
    }

}
